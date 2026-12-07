<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

test('Claude Code gets the server of the organisation with its own command', function (): void {
    aiClients(onPath: ['claude']);

    $this->artisan('mcp:install --client=claude --organisation=acme --yes')
        ->expectsOutputToContain('claude mcp add --transport http --scope user brewless-acme https://acme.brewless.eu/mcp')
        ->expectsOutputToContain('Run /mcp in Claude Code and pick brewless-acme to sign in.')
        ->expectsOutputToContain('Your AI client signs in to each Brewless organisation itself (a browser window opens per organisation). New connections are read-only until you allow more in Brewless.')
        ->assertSuccessful();

    Process::assertRan(static fn (PendingProcess $process): bool => $process->command === ['claude', 'mcp', 'add', '--transport', 'http', '--scope', 'user', 'brewless-acme', 'https://acme.brewless.eu/mcp']);
});

test('the command of the client is shown and asked for first', function (): void {
    aiClients(onPath: ['claude']);

    $this->artisan('mcp:install --client=claude --organisation=acme --scope=project')
        ->expectsOutputToContain('claude mcp add --transport http --scope project brewless-acme https://acme.brewless.eu/mcp')
        ->expectsConfirmation('Run this for Claude Code?', 'no')
        ->expectsOutputToContain('Left Claude Code as it is.')
        ->assertSuccessful();

    Process::assertDidntRun(static fn (PendingProcess $process): bool => is_array($process->command) && $process->command[0] === 'claude');
});

test('several organisations get an entry each in one run, with one plan', function (): void {
    aiClients(onPath: ['claude']);

    $exitCode = Artisan::call('mcp:install', ['--client' => ['claude'], '--organisation' => ['acme', 'globex'], '--yes' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and(substr_count($output, 'Brewless MCP for acme, globex'))->toBe(1)
        ->and($output)->toContain('acme: brewless-acme → https://acme.brewless.eu/mcp')
        ->and($output)->toContain('globex: brewless-globex → https://globex.brewless.eu/mcp');

    Process::assertRan(static fn (PendingProcess $process): bool => $process->command === ['claude', 'mcp', 'add', '--transport', 'http', '--scope', 'user', 'brewless-acme', 'https://acme.brewless.eu/mcp']);
    Process::assertRan(static fn (PendingProcess $process): bool => $process->command === ['claude', 'mcp', 'add', '--transport', 'http', '--scope', 'user', 'brewless-globex', 'https://globex.brewless.eu/mcp']);
});

test('an entry that is there already is not added again', function (): void {
    aiClients(onPath: ['claude']);
    clientConfig('.claude.json', ['mcpServers' => ['brewless-acme' => ['type' => 'http', 'url' => 'https://acme.brewless.eu/mcp']]]);

    $this->artisan('mcp:install --client=claude --organisation=acme --yes')
        ->expectsOutputToContain('brewless-acme is there already.')
        ->assertSuccessful();

    Process::assertDidntRun(static fn (PendingProcess $process): bool => is_array($process->command) && ($process->command[1] ?? null) === 'mcp');
});

test('an entry of the same name pointing elsewhere is replaced only after asking', function (): void {
    aiClients(onPath: ['claude']);
    clientConfig('.claude.json', ['mcpServers' => ['brewless-acme' => ['type' => 'http', 'url' => 'https://mcp.brewless.eu/mcp']]]);

    $this->artisan('mcp:install --client=claude --organisation=acme')
        ->expectsOutputToContain('brewless-acme points at https://mcp.brewless.eu/mcp now; it is replaced.')
        ->expectsConfirmation('Run these for Claude Code?', 'yes')
        ->assertSuccessful();

    Process::assertRan(static fn (PendingProcess $process): bool => $process->command === ['claude', 'mcp', 'remove', 'brewless-acme']);
    Process::assertRan(static fn (PendingProcess $process): bool => $process->command === ['claude', 'mcp', 'add', '--transport', 'http', '--scope', 'user', 'brewless-acme', 'https://acme.brewless.eu/mcp']);
});

test('Cursor\'s settings get the entry after a diff and a yes, and the rest stays as it was', function (): void {
    aiClients();
    $path = clientConfig('.cursor/mcp.json', ['mcpServers' => ['linear' => ['url' => 'https://mcp.linear.app/mcp']], 'theme' => 'dark']);

    $this->artisan('mcp:install --client=cursor --organisation=acme')
        ->expectsOutputToContain('+++ ~/.cursor/mcp.json')
        ->expectsOutputToContain('+    "brewless-acme": {')
        ->expectsConfirmation('Write ~/.cursor/mcp.json?', 'yes')
        ->expectsOutputToContain('Open Cursor Settings, MCP, and choose Connect next to brewless-acme.')
        ->assertSuccessful();

    expect(file_get_contents($path))->toBe(<<<'JSON'
        {
          "mcpServers": {
            "linear": {
              "url": "https://mcp.linear.app/mcp"
            },
            "brewless-acme": {
              "url": "https://acme.brewless.eu/mcp"
            }
          },
          "theme": "dark"
        }

        JSON);
});

test('a settings file keeps four spaces when it has them', function (): void {
    aiClients();
    $path = clientConfig('.cursor/mcp.json', ['mcpServers' => (object) []], '    ');

    $this->artisan('mcp:install --client=cursor --organisation=acme --yes')->assertSuccessful();

    expect(file_get_contents($path))->toBe("{\n    \"mcpServers\": {\n        \"brewless-acme\": {\n            \"url\": \"https://acme.brewless.eu/mcp\"\n        }\n    }\n}\n");
});

test('a settings file is left as it is when the answer is no', function (): void {
    aiClients();
    $path = clientConfig('.cursor/mcp.json', ['mcpServers' => ['linear' => ['url' => 'https://mcp.linear.app/mcp']]]);
    $before = file_get_contents($path);

    $this->artisan('mcp:install --client=cursor --organisation=acme')
        ->expectsConfirmation('Write ~/.cursor/mcp.json?', 'no')
        ->assertSuccessful();

    expect(file_get_contents($path))->toBe($before);
});

test('settings that are not valid JSON are not touched', function (): void {
    aiClients();
    @mkdir($this->home.'/.cursor', 0755, true);
    file_put_contents($this->home.'/.cursor/mcp.json', "{\n  // mine\n  \"mcpServers\": {}\n}\n");

    $this->artisan('mcp:install --client=cursor --organisation=acme --yes')
        ->expectsOutputToContain('~/.cursor/mcp.json is not valid JSON, so it was left as it is (it seems to hold comments).')
        ->assertFailed();

    expect(file_get_contents($this->home.'/.cursor/mcp.json'))->toBe("{\n  // mine\n  \"mcpServers\": {}\n}\n");
});

test('a project file is made for VS Code, readable by its owner only', function (): void {
    aiClients(onPath: ['code']);

    $this->artisan('mcp:install --client=vscode --organisation=acme --scope=project --yes')->assertSuccessful();

    $path = $this->project.'/.vscode/mcp.json';

    expect(json_decode((string) file_get_contents($path), true))->toBe(['servers' => ['brewless-acme' => ['type' => 'http', 'url' => 'https://acme.brewless.eu/mcp']]])
        ->and(fileperms($path) & 0777)->toBe(0600);

    Process::assertDidntRun(static fn (PendingProcess $process): bool => is_array($process->command) && $process->command[0] === 'code');
});

test('a file keeps its mode when it is changed', function (): void {
    aiClients();
    $path = clientConfig('.cursor/mcp.json', ['mcpServers' => (object) []]);
    chmod($path, 0644);

    $this->artisan('mcp:install --client=cursor --organisation=acme --yes')->assertSuccessful();

    expect(fileperms($path) & 0777)->toBe(0644);
});

test('the user settings of VS Code are changed with its own command', function (): void {
    aiClients(onPath: ['code']);

    $this->artisan('mcp:install --client=vscode --organisation=acme --yes')->assertSuccessful();

    Process::assertRan(static fn (PendingProcess $process): bool => $process->command === ['code', '--add-mcp', '{"name":"brewless-acme","type":"http","url":"https://acme.brewless.eu/mcp"}']);
});

test('Codex without its command gets a snippet to paste and no file', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=codex --organisation=acme --yes')
        ->expectsOutputToContain('to add by hand in ~/.codex/config.toml')
        ->expectsOutputToContain("[mcp_servers.brewless-acme]\n      url = \"https://acme.brewless.eu/mcp\"")
        ->assertSuccessful();

    expect(file_exists($this->home.'/.codex/config.toml'))->toBeFalse();
});

test('a client set up in its own screens gets the steps', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=claude-desktop --organisation=acme --yes')
        ->expectsOutputToContain('Add custom connector, with the name brewless-acme and the URL https://acme.brewless.eu/mcp')
        ->assertSuccessful();
});

test('without a terminal, the client has to be named', function (): void {
    aiClients();

    $this->artisan('mcp:install --organisation=acme --no-interaction')
        ->expectsOutputToContain('Pass --client=claude|codex|cursor|vscode|gemini|zed|windsurf|vibe|claude-desktop|chatgpt|le-chat')
        ->assertFailed();
});

test('without a terminal, the organisation has to be named', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=cursor --no-interaction')
        ->expectsOutputToContain('Pass --organisation=<slug> (repeat it for several organisations).')
        ->assertFailed();
});

test('without a terminal, a change takes --yes', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=cursor --organisation=acme --no-interaction')
        ->expectsOutputToContain('pass --yes')
        ->assertFailed();

    expect(file_exists($this->home.'/.cursor/mcp.json'))->toBeFalse();
});

test('--print shows everything and changes nothing', function (): void {
    aiClients(onPath: ['claude']);

    $this->artisan('mcp:install --client=claude --client=cursor --client=codex --organisation=acme --organisation=globex --print')
        ->expectsOutputToContain('claude mcp add --transport http --scope user brewless-globex https://globex.brewless.eu/mcp')
        ->expectsOutputToContain('In ~/.cursor/mcp.json:')
        ->expectsOutputToContain('"url": "https://globex.brewless.eu/mcp"')
        ->expectsOutputToContain('codex mcp add brewless-acme --url https://acme.brewless.eu/mcp')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertSuccessful();

    Process::assertDidntRun(static fn (PendingProcess $process): bool => is_array($process->command));
    expect(file_exists($this->home.'/.cursor/mcp.json'))->toBeFalse()
        ->and(file_exists($this->home.'/.claude.json'))->toBeFalse();
});

test('no token, header or secret is written anywhere', function (): void {
    aiClients(onPath: ['gemini']);
    signedIn('acme');
    config(['brewless.token' => 'bl_pipeline-secret']);

    $this->artisan('mcp:install --client=claude --client=cursor --client=windsurf --client=zed --client=gemini --organisation=acme --yes')->assertSuccessful();
    $this->artisan('mcp:install --client=cursor --client=vscode --organisation=acme --scope=project --yes')->assertSuccessful();

    $written = [
        $this->home.'/.claude.json',
        $this->home.'/.cursor/mcp.json',
        $this->home.'/.codeium/windsurf/mcp_config.json',
        $this->home.'/.config/zed/settings.json',
        $this->project.'/.cursor/mcp.json',
        $this->project.'/.vscode/mcp.json',
    ];

    foreach ($written as $path) {
        expect($path)->toBeFile()
            ->and(file_get_contents($path))->toContain('https://acme.brewless.eu/mcp')
            ->not->toMatch('/bl_|bearer|token|authorization|secret/i');
    }

    Process::assertDidntRun(static fn (PendingProcess $process): bool => preg_match('/bl_|bearer|token|authorization/i', is_array($process->command) ? implode(' ', $process->command) : $process->command) === 1);
});

test('the organisation lives under the configured host', function (): void {
    aiClients();
    config(['brewless.host' => 'test.brewless.eu']);

    $this->artisan('mcp:install --client=cursor --organisation=acme --yes')->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->home.'/.cursor/mcp.json'), true)['mcpServers']['brewless-acme']['url'])->toBe('https://acme.test.brewless.eu/mcp');
});

test('--name is for one organisation only', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=cursor --organisation=acme --organisation=globex --name=mine --yes')
        ->expectsOutputToContain('--name is for one organisation')
        ->assertFailed();
});

test('--name names the entry of one organisation', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=cursor --organisation=acme --name=work --yes')->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->home.'/.cursor/mcp.json'), true)['mcpServers'])->toHaveKey('work');
});

test('an organisation that cannot be a host name is refused', function (string $organisation): void {
    aiClients();

    $this->artisan('mcp:install', ['--client' => ['cursor'], '--organisation' => [$organisation], '--yes' => true])
        ->expectsOutputToContain('cannot be an organisation')
        ->assertFailed();

    expect(file_exists($this->home.'/.cursor/mcp.json'))->toBeFalse();
})->with(['evil.example#', 'a@evil.example/', '-acme', 'acme-', 'ac me']);

test('--url must be https unless it is a local host', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=cursor --organisation=acme --url=http://acme.example.com/mcp --yes')
        ->expectsOutputToContain('--url must use https')
        ->assertFailed();

    $this->artisan('mcp:install --client=cursor --organisation=acme --url=http://acme.brewless.test/mcp --yes')->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->home.'/.cursor/mcp.json'), true)['mcpServers']['brewless-acme']['url'])->toBe('http://acme.brewless.test/mcp');
});

test('an interactive run offers the organisations this machine is signed in to', function (): void {
    aiClients();
    signedIn('acme');
    signedIn('globex');

    $this->artisan('mcp:install --client=cursor --yes')
        ->expectsChoice('Which organisations?', ['globex'], ['acme', 'globex'])
        ->assertSuccessful();

    expect(array_keys(json_decode((string) file_get_contents($this->home.'/.cursor/mcp.json'), true)['mcpServers']))->toBe(['brewless-globex']);
});

test('an interactive run without a sign-in asks for the organisation', function (): void {
    aiClients();

    $this->artisan('mcp:install --client=cursor --yes')
        ->expectsQuestion('Which organisation?', 'acme')
        ->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->home.'/.cursor/mcp.json'), true)['mcpServers'])->toHaveKey('brewless-acme');
});

test('a settings file that is a link is written where it points, and the link stays', function (): void {
    aiClients();
    $target = clientConfig('dotfiles/cursor-mcp.json', ['mcpServers' => (object) []]);
    mkdir($this->home.'/.cursor', 0755, true);
    symlink($target, $this->home.'/.cursor/mcp.json');

    $this->artisan('mcp:install --client=cursor --organisation=acme --yes')->assertSuccessful();

    expect(is_link($this->home.'/.cursor/mcp.json'))->toBeTrue()
        ->and(json_decode((string) file_get_contents($target), true)['mcpServers'])->toHaveKey('brewless-acme');
});

test('a link to a file outside the home and the project is only followed after asking', function (): void {
    aiClients();
    $outside = sys_get_temp_dir().'/brewless-outside-'.bin2hex(random_bytes(4)).'.json';
    file_put_contents($outside, "{}\n");
    mkdir($this->home.'/.cursor', 0755, true);
    symlink($outside, $this->home.'/.cursor/mcp.json');

    try {
        $this->artisan('mcp:install --client=cursor --organisation=acme')
            ->expectsConfirmation('~/.cursor/mcp.json is a link to '.realpath($outside).'. Write there?', 'no')
            ->assertSuccessful();

        expect(file_get_contents($outside))->toBe("{}\n");
    } finally {
        unlink($outside);
    }
});
