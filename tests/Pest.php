<?php

declare(strict_types=1);

use App\Support\Credentials;
use App\Support\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');

/*
| Every test gets its own place for sign-ins and its own project directory,
| never talks to a real server and never really waits.
*/
uses()->beforeEach(function (): void {
    $this->home = sys_get_temp_dir().'/brewless-cli-test-'.bin2hex(random_bytes(6));
    $this->project = $this->home.'/project';
    mkdir($this->project, 0700, true);

    config(['brewless.home' => $this->home, 'brewless.user_home' => $this->home, 'brewless.host' => 'brewless.eu', 'brewless.scheme' => 'https', 'brewless.token' => null]);

    $this->previousDirectory = getcwd();
    chdir($this->project);

    // Questions are answered by the test: a prompt falls back to one that can be expected.
    app()->instance('env', 'testing');

    Http::preventStrayRequests();
    Sleep::fake();
})->afterEach(function (): void {
    chdir($this->previousDirectory);

    exec('rm -rf '.escapeshellarg($this->home));
})->in('Feature');

/**
 * Sign this machine in to an organisation, as `brewless login` leaves it.
 */
function signedIn(string $organisation = 'acme'): void
{
    resolve(Credentials::class)->store('brewless.eu', $organisation, 'bl_test-token', 'ada@example.test', null);
}

/**
 * Put a brewless.yml in the project the test runs in.
 */
function project(string $organisation = 'acme', string $application = 'shop'): void
{
    (new Project($organisation, $application, 'laravel'))->write((string) getcwd());
}

/**
 * The applications answer of an organisation with one application and its environments.
 *
 * @return array<string, mixed>
 */
function applications(): array
{
    return ['data' => [[
        'id' => 'app1',
        'name' => 'Shop',
        'slug' => 'shop',
        'framework' => 'laravel',
        'environments' => [
            ['id' => 'env1', 'slug' => 'production', 'name' => 'Production'],
            ['id' => 'env2', 'slug' => 'staging', 'name' => 'Staging'],
        ],
    ]]];
}

/**
 * A release as the api returns it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function release(array $overrides = []): array
{
    return [
        'id' => 'r2',
        'number' => 2,
        'status' => 'queued',
        'source' => 'build',
        'commit' => str_repeat('a', 40),
        'actor_name' => 'Ada',
        'can_roll_back' => false,
        'migrations_since' => false,
        'migration_output' => null,
        'created_at' => '2026-10-06T14:00:00Z',
        'operation' => ['error_message' => null, 'steps' => []],
        ...$overrides,
    ];
}

/**
 * brewless.yml as the client sent it: base64 JSON in manifest_encoded, which the
 * firewall in front of Brewless does not read as an attack (BL-422).
 *
 * @return array<string, mixed>
 */
function sentManifest(Request $request): array
{
    $manifest = json_decode((string) base64_decode((string) ($request['manifest_encoded'] ?? ''), true), true);

    return is_array($manifest) ? $manifest : [];
}

/**
 * The command lines of AI clients on this machine: which are on the PATH, and
 * what each prints for --version. Every other command succeeds and prints nothing.
 *
 * @param  list<string>  $onPath
 * @param  array<string, string>  $versions
 */
function aiClients(array $onPath = [], array $versions = []): void
{
    Process::fake(static function (PendingProcess $process) use ($onPath, $versions) {
        $command = $process->command;

        if (is_string($command) && preg_match("/^command -v '?([a-z-]+)'?$/", $command, $match) === 1) {
            return in_array($match[1], $onPath, true) ? Process::result('/usr/local/bin/'.$match[1]) : Process::result('', '', 1);
        }

        if (is_array($command) && ($command[1] ?? null) === '--version') {
            return Process::result($versions[$command[0]] ?? '');
        }

        return Process::result();
    });
}

/**
 * Write an AI client's settings file under the test's home directory.
 *
 * @param  array<string, mixed>  $data
 */
function clientConfig(string $relative, array $data, string $indent = '  '): string
{
    $path = test()->home.'/'.$relative;
    @mkdir(dirname($path), 0755, true);

    $json = (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $json = (string) preg_replace_callback('/^(?: {4})+/m', static fn (array $m): string => str_repeat($indent, intdiv(strlen($m[0]), 4)), $json);
    file_put_contents($path, $json."\n");

    return $path;
}

/**
 * An organisation's MCP host as Brewless answers a client that has not signed in.
 *
 * @param  array{resource?: string, switched_off?: bool, date?: string, issuer?: string, s256?: bool}  $options
 * @return array<string, mixed>
 */
function mcpHost(string $organisation, array $options = [], string $domain = 'brewless.eu'): array
{
    $origin = 'https://'.$organisation.'.'.$domain;
    $headers = ['Date' => $options['date'] ?? gmdate('D, d M Y H:i:s').' GMT'];

    return [
        $origin.'/.well-known/oauth-protected-resource/mcp' => Http::response([
            'resource' => $options['resource'] ?? $origin.'/mcp',
            'authorization_servers' => [$origin],
            'scopes_supported' => ['mcp:read', 'mcp:write'],
        ], 200, $headers),
        $origin.'/.well-known/oauth-authorization-server' => Http::response([
            'issuer' => $options['issuer'] ?? $origin,
            'authorization_endpoint' => $origin.'/oauth/authorize',
            'token_endpoint' => $origin.'/oauth/token',
            'code_challenge_methods_supported' => ($options['s256'] ?? true) ? ['S256'] : ['plain'],
            'client_id_metadata_document_supported' => true,
        ], 200, $headers),
        $origin.'/mcp' => ($options['switched_off'] ?? false)
            ? Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32001, 'message' => 'Brewless MCP is switched off.', 'data' => ['reason' => 'switched_off']]], 503, $headers)
            : Http::response(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32002, 'message' => 'Sign in again.']], 401, [
                ...$headers,
                'WWW-Authenticate' => 'Bearer resource_metadata="'.$origin.'/.well-known/oauth-protected-resource/mcp", scope="mcp:read"',
            ]),
    ];
}
