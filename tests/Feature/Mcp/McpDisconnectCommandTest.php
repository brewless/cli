<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

test('the client\'s own command removes one organisation\'s entry and leaves the other', function (): void {
    aiClients(onPath: ['claude']);
    clientConfig('.claude.json', ['mcpServers' => [
        'brewless-acme' => ['type' => 'http', 'url' => 'https://acme.brewless.eu/mcp'],
        'brewless-globex' => ['type' => 'http', 'url' => 'https://globex.brewless.eu/mcp'],
    ]]);

    $this->artisan('mcp:disconnect --organisation=acme --yes')
        ->expectsOutputToContain('claude mcp remove brewless-acme')
        ->expectsOutputToContain('Removed brewless-acme from Claude Code.')
        ->expectsOutputToContain('The connection to acme still exists in Brewless until you revoke it in its console: https://acme.brewless.eu/account/mcp')
        ->assertSuccessful();

    Process::assertRan(static fn (PendingProcess $process): bool => $process->command === ['claude', 'mcp', 'remove', 'brewless-acme']);
    Process::assertDidntRun(static fn (PendingProcess $process): bool => $process->command === ['claude', 'mcp', 'remove', 'brewless-globex']);
});

test('a settings file loses one organisation\'s entry after a diff and a yes, and keeps the rest', function (): void {
    aiClients();
    $path = clientConfig('.cursor/mcp.json', ['mcpServers' => [
        'linear' => ['url' => 'https://mcp.linear.app/mcp'],
        'brewless-acme' => ['url' => 'https://acme.brewless.eu/mcp'],
        'brewless-globex' => ['url' => 'https://globex.brewless.eu/mcp'],
    ]]);

    $this->artisan('mcp:disconnect --organisation=acme')
        ->expectsOutputToContain('-    "brewless-acme": {')
        ->expectsConfirmation('Write ~/.cursor/mcp.json?', 'yes')
        ->expectsOutputToContain('https://acme.brewless.eu/account/mcp')
        ->assertSuccessful();

    expect(file_get_contents($path))->toBe(<<<'JSON'
        {
          "mcpServers": {
            "linear": {
              "url": "https://mcp.linear.app/mcp"
            },
            "brewless-globex": {
              "url": "https://globex.brewless.eu/mcp"
            }
          }
        }

        JSON);
});

test('an interactive run offers the organisations the clients have', function (): void {
    aiClients();
    $path = clientConfig('.cursor/mcp.json', ['mcpServers' => [
        'brewless-acme' => ['url' => 'https://acme.brewless.eu/mcp'],
        'brewless-globex' => ['url' => 'https://globex.brewless.eu/mcp'],
    ]]);

    $this->artisan('mcp:disconnect --yes')
        ->expectsChoice('Which organisations should be removed?', ['globex'], ['acme', 'globex'])
        ->expectsOutputToContain('https://globex.brewless.eu/account/mcp')
        ->assertSuccessful();

    expect(array_keys(json_decode((string) file_get_contents($path), true)['mcpServers']))->toBe(['brewless-acme']);
});

test('without a terminal, the organisation has to be named', function (): void {
    aiClients();

    $this->artisan('mcp:disconnect --no-interaction')
        ->expectsOutputToContain('Pass --organisation=<slug>')
        ->assertFailed();
});

test('an organisation without entries is said so, with its console', function (): void {
    aiClients();

    $this->artisan('mcp:disconnect --organisation=acme --yes')
        ->expectsOutputToContain('No entry of acme was found in your AI clients.')
        ->expectsOutputToContain('https://acme.brewless.eu/account/mcp')
        ->assertSuccessful();
});

test('--client narrows the clients', function (): void {
    aiClients();
    $cursor = clientConfig('.cursor/mcp.json', ['mcpServers' => ['brewless-acme' => ['url' => 'https://acme.brewless.eu/mcp']]]);
    $windsurf = clientConfig('.codeium/windsurf/mcp_config.json', ['mcpServers' => ['brewless-acme' => ['serverUrl' => 'https://acme.brewless.eu/mcp']]]);

    $this->artisan('mcp:disconnect --client=windsurf --organisation=acme --yes')->assertSuccessful();

    expect(json_decode((string) file_get_contents($cursor), true)['mcpServers'])->toHaveKey('brewless-acme')
        ->and(json_decode((string) file_get_contents($windsurf), true)['mcpServers'])->toBe([]);
});
