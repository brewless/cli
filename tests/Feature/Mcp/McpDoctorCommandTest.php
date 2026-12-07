<?php

declare(strict_types=1);

use App\Support\Mcp\Probe;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Host names resolve, except the ones given.
 *
 * @param  list<string>  $unresolved
 */
function resolvingHosts(array $unresolved = []): void
{
    app()->instance(Probe::class, new class($unresolved) extends Probe
    {
        /** @param list<string> $unresolved */
        public function __construct(private array $unresolved) {}

        public function resolves(string $host): bool
        {
            return ! in_array($host, $this->unresolved, true);
        }
    });
}

beforeEach(function (): void {
    resolvingHosts();
    aiClients();
    clientConfig('.cursor/mcp.json', ['mcpServers' => [
        'brewless-acme' => ['url' => 'https://acme.brewless.eu/mcp'],
        'brewless-globex' => ['url' => 'https://globex.brewless.eu/mcp'],
    ]]);
});

test('every check passes for an organisation that is set up right', function (): void {
    Http::fake([...mcpHost('acme'), ...mcpHost('globex')]);

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('acme https://acme.brewless.eu/mcp')
        ->expectsOutputToContain('✓ Cursor has brewless-acme (user).')
        ->expectsOutputToContain('✓ acme.brewless.eu resolves.')
        ->expectsOutputToContain('✓ The TLS certificate of acme.brewless.eu is valid.')
        ->expectsOutputToContain('✓ The protected resource metadata names https://acme.brewless.eu/mcp and its authorisation server.')
        ->expectsOutputToContain('✓ The authorisation server metadata is as AI clients expect.')
        ->expectsOutputToContain('✓ /mcp asks for a sign-in the way AI clients expect.')
        ->expectsOutputToContain('✓ The clock of this machine agrees with the server\'s.')
        ->expectsOutputToContain('globex https://globex.brewless.eu/mcp')
        ->doesntExpectOutputToContain('✗')
        ->assertSuccessful();

    Http::assertNotSent(static fn (Request $request): bool => $request->hasHeader('Authorization'));
});

test('metadata naming another organisation fails', function (): void {
    Http::fake([...mcpHost('acme', ['resource' => 'https://globex.brewless.eu/mcp']), ...mcpHost('globex')]);

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('✗ The protected resource metadata names https://globex.brewless.eu/mcp, not https://acme.brewless.eu/mcp.')
        ->assertFailed();
});

test('an organisation switched off fails, the other passes', function (): void {
    Http::fake([...mcpHost('acme'), ...mcpHost('globex', ['switched_off' => true])]);

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('✓ /mcp asks for a sign-in the way AI clients expect.')
        ->expectsOutputToContain('✗ Brewless MCP is switched off: Brewless MCP is switched off.')
        ->assertFailed();
});

test('authorisation server metadata without S256 or with another issuer fails', function (): void {
    Http::fake([...mcpHost('acme', ['s256' => false, 'issuer' => 'https://brewless.eu']), ...mcpHost('globex')]);

    $this->artisan('mcp:doctor --organisation=acme')
        ->expectsOutputToContain('its issuer is https://brewless.eu, not https://acme.brewless.eu; it does not offer PKCE with S256')
        ->assertFailed();
});

test('an entry on a host that is not an organisation fails with the fix', function (): void {
    clientConfig('.claude.json', ['mcpServers' => ['brewless' => ['type' => 'http', 'url' => 'https://mcp.brewless.eu/mcp']]]);
    Http::fake([...mcpHost('acme'), ...mcpHost('globex')]);

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('✗ Claude Code: brewless points at https://mcp.brewless.eu/mcp, which is not an organisation\'s server. Brewless MCP is on each organisation\'s own host now: run brewless mcp:install --organisation=<slug>, then remove brewless from ~/.claude.json.')
        ->assertFailed();
});

test('a host that does not resolve fails', function (): void {
    resolvingHosts(['globex.brewless.eu']);
    Http::fake(mcpHost('acme'));

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('✓ acme.brewless.eu resolves.')
        ->expectsOutputToContain('✗ globex.brewless.eu does not resolve.')
        ->assertFailed();
});

test('a clock far off the server\'s is a warning', function (): void {
    Http::fake([...mcpHost('acme', ['date' => gmdate('D, d M Y H:i:s', time() - 300).' GMT']), ...mcpHost('globex')]);

    $this->artisan('mcp:doctor --organisation=acme')
        ->expectsOutputToContain('! The clock of this machine is 300 seconds off the server\'s.')
        ->assertSuccessful();
});

test('a settings file that is not valid JSON fails', function (): void {
    file_put_contents($this->home.'/.cursor/mcp.json', '{"mcpServers": ');
    Http::fake(mcpHost('acme'));

    $this->artisan('mcp:doctor --organisation=acme')
        ->expectsOutputToContain('✗ ~/.cursor/mcp.json is not valid JSON')
        ->assertFailed();
});

test('a client below the version known to work is a warning', function (): void {
    aiClients(onPath: ['claude', 'codex'], versions: ['claude' => '1.0.3 (Claude Code)', 'codex' => 'codex-cli 0.60.1']);
    Http::fake([...mcpHost('acme'), ...mcpHost('globex')]);

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('! Claude Code is 1.0.3; Brewless MCP is known to work from 2.0.0. Update it.')
        ->expectsOutputToContain('✓ Codex 0.60.1.')
        ->assertSuccessful();
});

test('an entry pointing at another URL of its organisation fails', function (): void {
    clientConfig('.cursor/mcp.json', ['mcpServers' => ['brewless-acme' => ['url' => 'https://acme.brewless.eu/sse']]]);
    Http::fake(mcpHost('acme'));

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('✗ Cursor has brewless-acme pointing at https://acme.brewless.eu/sse, not https://acme.brewless.eu/mcp.')
        ->assertFailed();
});

test('HTTPS_PROXY is mentioned', function (): void {
    $before = getenv('HTTPS_PROXY');
    putenv('HTTPS_PROXY=http://proxy.internal:3128');
    Http::fake([...mcpHost('acme'), ...mcpHost('globex')]);

    try {
        $this->artisan('mcp:doctor')
            ->expectsOutputToContain('HTTPS_PROXY is set')
            ->assertSuccessful();
    } finally {
        putenv($before === false ? 'HTTPS_PROXY' : 'HTTPS_PROXY='.$before);
    }
});

test('without entries or organisations doctor says what to do', function (): void {
    unlink($this->home.'/.cursor/mcp.json');

    $this->artisan('mcp:doctor')
        ->expectsOutputToContain('No AI client on this machine has Brewless MCP.')
        ->assertFailed();
});
