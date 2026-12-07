<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    clientConfig('.claude.json', ['mcpServers' => [
        'brewless-acme' => ['type' => 'http', 'url' => 'https://acme.brewless.eu/mcp'],
        'github' => ['type' => 'http', 'url' => 'https://api.githubcopilot.com/mcp/'],
    ]]);
    clientConfig('.cursor/mcp.json', ['mcpServers' => [
        'brewless-acme' => ['url' => 'https://acme.brewless.eu/mcp'],
        'brewless-globex' => ['url' => 'https://globex.brewless.eu/mcp'],
    ]]);

    Http::fake([...mcpHost('acme'), ...mcpHost('globex', ['switched_off' => true])]);
});

test('status groups the entries per organisation and says whether each server answers', function (): void {
    $this->artisan('mcp:status')
        ->expectsOutputToContain('acme https://acme.brewless.eu/mcp')
        ->expectsOutputToContain('claude (user, brewless-acme), cursor (user, brewless-acme)')
        ->expectsOutputToContain('globex https://globex.brewless.eu/mcp')
        ->expectsOutputToContain('Brewless MCP is switched off.')
        ->expectsOutputToContain('https://acme.brewless.eu/account/mcp')
        ->expectsOutputToContain('https://globex.brewless.eu/account/mcp')
        ->doesntExpectOutputToContain('github')
        ->assertSuccessful();
});

test('status sends no token', function (): void {
    signedIn('acme');

    $this->artisan('mcp:status')->assertSuccessful();

    Http::assertNotSent(static fn (Request $request): bool => $request->hasHeader('Authorization'));
});

test('--json is keyed by organisation', function (): void {
    Artisan::call('mcp:status', ['--json' => true]);
    $status = json_decode(Artisan::output(), true);

    expect($status['host'])->toBe('brewless.eu')
        ->and(array_keys($status['organisations']))->toBe(['acme', 'globex'])
        ->and($status['organisations']['acme'])->toMatchArray([
            'endpoint' => 'https://acme.brewless.eu/mcp',
            'console' => 'https://acme.brewless.eu/account/mcp',
            'reachable' => true,
            'mcp' => 'on',
            'metadata' => true,
            'challenge' => true,
            'protocol_versions' => null,
        ])
        ->and($status['organisations']['acme']['entries'])->toBe([
            ['client' => 'claude', 'name' => 'brewless-acme', 'url' => 'https://acme.brewless.eu/mcp', 'scope' => 'user', 'file' => '~/.claude.json'],
            ['client' => 'cursor', 'name' => 'brewless-acme', 'url' => 'https://acme.brewless.eu/mcp', 'scope' => 'user', 'file' => '~/.cursor/mcp.json'],
        ])
        ->and($status['organisations']['globex'])->toMatchArray(['mcp' => 'switched_off', 'message' => 'Brewless MCP is switched off.'])
        ->and($status['other_entries'])->toBe([]);
});

test('--organisation narrows the list and checks an organisation without entries', function (): void {
    Http::fake(mcpHost('initech'));

    Artisan::call('mcp:status', ['--json' => true, '--organisation' => ['initech']]);
    $status = json_decode(Artisan::output(), true);

    expect(array_keys($status['organisations']))->toBe(['initech'])
        ->and($status['organisations']['initech'])->toMatchArray(['entries' => [], 'mcp' => 'on']);
});

test('status works on the test host', function (): void {
    config(['brewless.host' => 'test.brewless.eu']);
    clientConfig('.cursor/mcp.json', ['mcpServers' => ['brewless-acme' => ['url' => 'https://acme.test.brewless.eu/mcp']]]);
    clientConfig('.claude.json', []);
    Http::fake(mcpHost('acme', domain: 'test.brewless.eu'));

    Artisan::call('mcp:status', ['--json' => true]);
    $status = json_decode(Artisan::output(), true);

    expect($status['organisations']['acme'])->toMatchArray(['endpoint' => 'https://acme.test.brewless.eu/mcp', 'mcp' => 'on', 'metadata' => true, 'challenge' => true]);
});

test('a server that does not answer is reported plainly', function (): void {
    Http::fake(['*' => static fn () => throw new ConnectionException('cURL error 28: timed out')]);

    $this->artisan('mcp:status --organisation=initech')
        ->expectsOutputToContain('It did not answer.')
        ->assertSuccessful();
});
