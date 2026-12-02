<?php

declare(strict_types=1);

use App\Support\RecoveryKeyPair;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    signedIn();
    project();
});

const BACKUPS = 'https://acme.brewless.eu/cli/api/environments/env1/backups';

/**
 * The backups of production as Brewless reports them.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function backupStatus(array $overrides = []): array
{
    return [
        'enabled' => true,
        'protection' => 'protected',
        'schedule' => ['kind' => 'daily', 'at' => '03:30', 'timezone' => 'Europe/Amsterdam'],
        'retention' => ['last' => 3, 'hourly' => 0, 'daily' => 30, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0],
        'lock' => ['mode' => 'governance', 'days' => 37],
        'secrets' => true,
        'last_run' => ['id' => 'run1', 'status' => 'successful', 'trigger' => 'schedule', 'started_at' => '2026-12-02T02:30:01Z', 'finished_at' => '2026-12-02T02:41:12Z'],
        'last_success_at' => '2026-12-02T02:41:12Z',
        'next_run_at' => '2026-12-03T02:30:00Z',
        'overdue' => false,
        'items' => [['name' => 'shop-production', 'kind' => 'serverless_database', 'state' => 'protected'], ['name' => 'shop-cache', 'kind' => 'redis', 'state' => 'unsupported', 'reason' => 'no_export_api']],
        'destinations' => [['id' => 'd1', 'name' => 'Primary', 'role' => 'primary', 'kind' => 'scaleway', 'region' => 'nl-ams', 'status' => 'ok']],
        'estimate' => ['monthly_cents' => 120, 'currency' => 'EUR'],
        'recovery_key_confirmed_at' => '2026-12-01T10:00:00Z',
        'warnings' => [],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function backupRun(string $status, array $overrides = []): array
{
    return ['id' => 'run2', 'status' => $status, 'items' => [], 'error' => null, ...$overrides];
}

/**
 * @param  array<string, mixed>  $result
 * @return array<string, mixed>
 */
function backupOperation(string $status, array $result = [], ?string $error = null): array
{
    return ['id' => 'op1', 'status' => $status, 'steps' => [['name' => 'restore', 'label' => 'Restored from the snapshot', 'status' => $status === 'succeeded' ? 'succeeded' : 'pending']], 'result' => $result, 'error_message' => $error];
}

/**
 * What the runner does with the public key: RSA-OAEP with SHA-256, raw RSA after the padding.
 */
function encryptForHandover(string $publicKey, string $message): string
{
    $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split($publicKey, 64, "\n")."-----END PUBLIC KEY-----\n";
    $size = intdiv(openssl_pkey_get_details(openssl_pkey_get_public($pem))['bits'] + 7, 8);
    $block = hash('sha256', '', true).str_repeat("\0", $size - strlen($message) - 66)."\x01".$message;
    $seed = random_bytes(32);
    $maskedBlock = $block ^ RecoveryKeyPair::mask($seed, $size - 33);
    $encoded = "\0".($seed ^ RecoveryKeyPair::mask($maskedBlock, 32)).$maskedBlock;

    openssl_public_encrypt($encoded, $ciphertext, $pem, OPENSSL_NO_PADDING);

    return base64_encode($ciphertext);
}

test('backup:status shows the last and next run, what is protected and where it goes', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus(['warnings' => ['Production and its backups share one Scaleway account.']])]),
    ]);

    $this->artisan('backup:status', ['environment' => 'production'])
        ->expectsOutputToContain('protected')
        ->expectsOutputToContain('daily at 03:30 (Europe/Amsterdam)')
        ->expectsOutputToContain('3 last, 30 daily')
        ->expectsOutputToContain('governance, 37 days')
        ->expectsOutputToContain('about €1.20 a month')
        ->expectsOutputToContain('unsupported (no_export_api)')
        ->expectsOutputToContain('share one Scaleway account')
        ->assertSuccessful();
});

test('backup:status fails when the backups are overdue, and says when they are off', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::sequence()
            ->push(['data' => backupStatus(['overdue' => true, 'protection' => 'unprotected'])])
            ->push(['data' => ['enabled' => false]]),
    ]);

    $this->artisan('backup:status', ['environment' => 'production'])->expectsOutputToContain('are overdue')->assertFailed();
    $this->artisan('backup:status', ['environment' => 'production'])->expectsOutputToContain('Backups by Brewless are off for production.')->assertSuccessful();
});

test('backup:list shows the recovery points per destination', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/points' => Http::response(['data' => [
            ['destination' => ['id' => 'd1', 'name' => 'Primary', 'role' => 'primary', 'kind' => 'scaleway', 'region' => 'nl-ams'], 'points' => [
                ['point' => 'run:59ee', 'run_id' => '59ee', 'taken_at' => '2026-12-02T02:41:12Z', 'pinned' => true, 'items' => [['name' => 'shop-production', 'kind' => 'database'], ['name' => 'config', 'kind' => 'config']]],
            ]],
            ['destination' => ['id' => 'd2', 'name' => 'Bunny DE', 'role' => 'secondary', 'kind' => 'bunny', 'region' => 'de'], 'points' => []],
        ]]),
    ]);

    $this->artisan('backup:list', ['environment' => 'production'])
        ->expectsOutputToContain('Primary')
        ->expectsOutputToContain('shop-production, config')
        ->expectsOutputToContain('No recovery point here yet.')
        ->assertSuccessful();
});

test('backup:run starts a backup, and with --wait follows it to its end', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/runs' => Http::response(['data' => backupRun('pending')], 201),
        BACKUPS.'/runs/run2' => Http::sequence()
            ->push(['data' => backupRun('running')])
            ->push(['data' => backupRun('partial', ['items' => [
                ['name' => 'shop-production', 'kind' => 'database', 'status' => 'successful'],
                ['name' => 'shop-files', 'kind' => 'bucket', 'status' => 'failed', 'error' => ['code' => 'source_denied', 'message' => 'The runner may not read this bucket.']],
            ]])]),
    ]);

    $this->artisan('backup:run', ['environment' => 'production'])->expectsOutputToContain('Follow it with: brewless backup:status production')->assertSuccessful();

    $this->artisan('backup:run', ['environment' => 'production', '--wait' => true])
        ->expectsOutputToContain('running')
        ->expectsOutputToContain('partial: at least one item failed')
        ->expectsOutputToContain('shop-files (bucket): The runner may not read this bucket.')
        ->assertFailed();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/runs' && $request['trigger'] === 'cli' && str_starts_with($request['key'], 'cli-'));
});

test('backup:verify checks a sample, or everything with --full', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/verify' => Http::response(['data' => backupRun('running')], 201),
        BACKUPS.'/runs/run2' => Http::response(['data' => backupRun('successful')]),
    ]);

    $this->artisan('backup:verify', ['environment' => 'production', '--full' => true])
        ->expectsOutputToContain('every byte')
        ->expectsOutputToContain('The backups of production are sound.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/verify' && $request['full'] === true);
});

test('backup:restore restores into a new database by default and never asks to overwrite', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/restores' => Http::response(['data' => backupOperation('running')], 201),
        '*/cli/api/operations/op1' => Http::response(['data' => backupOperation('succeeded', ['summary' => 'Restored shop-production into a new database.', 'target' => ['kind' => 'serverless_database', 'name' => 'shop-restore-0212'], 'next' => 'Check it, then switch to it in the console.'])]),
    ]);

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--point' => '59ee'])
        ->expectsOutputToContain('Production is not touched.')
        ->expectsOutputToContain('Restored from the snapshot')
        ->expectsOutputToContain('Restored into: shop-restore-0212')
        ->expectsOutputToContain('switch to it in the console')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/restores'
        && $request['item'] === ['kind' => 'database', 'name' => 'shop-production']
        && $request['point'] === 'run:59ee' && $request['to'] === 'new' && $request['overwrite'] === false && $request['confirm'] === null);
});

test('backup:restore overwrites only after the name is typed, or given to --force', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/restores' => Http::response(['data' => backupOperation('succeeded', ['summary' => 'Restored.'])], 201),
    ]);

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-production'])
        ->expectsOutputToContain('What changed since that point is lost.')
        ->expectsQuestion('Type the name of the database to overwrite it', 'shop')
        ->expectsOutputToContain('Nothing was restored.')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request->url() === BACKUPS.'/restores');

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-production', '--force' => 'shop-staging'])
        ->expectsOutputToContain('but the restore overwrites shop-production')
        ->assertFailed();

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-production', '--force' => 'shop-production'])
        ->expectsOutputToContain('Restored.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/restores' && $request['overwrite'] === true && $request['confirm'] === 'shop-production');
});

test('backup:restore wants one thing to restore, and passes on a failed restore', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/restores' => Http::response(['data' => backupOperation('failed', [], 'The recovery point is not at that destination.')], 201),
    ]);

    $this->artisan('backup:restore', ['environment' => 'production'])->expectsOutputToContain('--database=<name> or --bucket=<name>')->assertFailed();
    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'a', '--path' => ['x']])->expectsOutputToContain('a database is restored whole')->assertFailed();
    $this->artisan('backup:restore', ['environment' => 'production', '--bucket' => 'shop-files', '--path' => ['invoices/']])->expectsOutputToContain('not at that destination')->assertFailed();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/restores' && $request['paths'] === ['invoices/'] && $request['item']['kind'] === 'bucket');
});

test('backup:download saves the dump from the link into your own bucket, or only prints it', function (): void {
    $link = 'https://brewless-backup-1f116b86341d-fr-par.s3.fr-par.scw.cloud/downloads/shop-production.sql.zst?X-Amz-Signature=abc';

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/downloads' => Http::response(['data' => backupOperation('succeeded', ['download' => ['url' => $link, 'filename' => 'shop-production.sql.zst', 'bytes' => 2097152, 'expires_at' => '2026-12-02T12:00:00Z']])], 201),
        'https://brewless-backup-1f116b86341d-fr-par.s3.fr-par.scw.cloud/*' => Http::response('dump-bytes'),
    ]);

    $this->artisan('backup:download', ['environment' => 'production', '--database' => 'shop-production'])
        ->expectsOutputToContain('does not pass through Brewless')
        ->expectsOutputToContain('Saved to shop-production.sql.zst (2.0 MB).')
        ->assertSuccessful();

    expect(file_get_contents($this->project.'/shop-production.sql.zst'))->toBe('dump-bytes')
        ->and(substr(sprintf('%o', fileperms($this->project.'/shop-production.sql.zst')), -4))->toBe('0600');

    $this->artisan('backup:download', ['environment' => 'production', '--path' => 'invoices/1.pdf', '--link' => true])
        ->expectsOutputToContain($link)
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/downloads' && $request['path'] === 'invoices/1.pdf' && $request['item'] === null);
    $this->artisan('backup:download', ['environment' => 'production'])->expectsOutputToContain('--database=<name> or --path=<key>')->assertFailed();
});

test('backup:kit writes the Recovery Kit to a folder and nothing outside it', function (): void {
    $folder = $this->home.'/kit';

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/kit' => Http::sequence()
            ->push(['data' => ['files' => ['RECOVERY.md' => '# Recovery', 'recovery.json' => '{"version":1}', '../outside.txt' => 'no'], 'hash' => 'sha256:1', 'written_at' => '2026-12-02T02:41:12Z', 'links' => [['name' => 'brewless-backup linux/amd64', 'url' => 'https://github.com/brewless/backup/releases/download/v1.0.0/brewless-backup-linux-amd64', 'sha256' => 'ab12']]]])
            ->push(['data' => ['files' => []]]),
    ]);

    $this->artisan('backup:kit', ['environment' => 'production', '--output' => $folder])
        ->expectsOutputToContain('(2 files')
        ->expectsOutputToContain('It holds no key')
        ->expectsOutputToContain('sha256 ab12')
        ->assertSuccessful();

    expect(File::get($folder.'/RECOVERY.md'))->toBe('# Recovery')
        ->and(File::exists($this->home.'/outside.txt'))->toBeFalse();

    $this->artisan('backup:kit', ['environment' => 'production'])->expectsOutputToContain('after the first successful backup')->assertFailed();
});

test('backup:recovery-key decrypts the handover on this machine, asks part of it back and confirms', function (): void {
    $key = 'Zm9vYmFyYmF6cXV4LWNvcnJlY3QtaG9yc2U';
    $sentKey = null;

    Http::fake(function (Request $request) use (&$sentKey, $key) {
        return match (true) {
            str_ends_with($request->url(), '/cli/api/applications') => Http::response(applications()),
            $request->url() === BACKUPS.'/recovery-keys' => (function () use ($request, &$sentKey) {
                $sentKey = $request['public_key'];

                return Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 201);
            })(),
            $request->url() === BACKUPS.'/recovery-keys/req1' => Http::response(['data' => ['id' => 'req1', 'status' => 'ready', 'algorithm' => 'RSA-OAEP-256', 'ciphertext' => encryptForHandover($sentKey, $key)]]),
            $request->url() === BACKUPS.'/recovery-keys/req1/confirm' => Http::response(['data' => ['confirmed_at' => '2026-12-02T10:00:00Z']]),
        };
    });

    // The places asked back are random; the same seed gives the same places.
    mt_srand(7);
    $positions = array_rand(range(0, strlen($key) - 1), 4);
    sort($positions);
    mt_srand(7);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsOutputToContain($key)
        ->expectsQuestion('To check you stored it: type characters '.implode(', ', array_map(static fn (int $p): int => $p + 1, $positions)).' of the key, one after the other', implode('', array_map(static fn (int $p): string => $key[$p], $positions)))
        ->expectsOutputToContain('Recovery key confirmed.')
        ->assertSuccessful();

    // Brewless got a public key, never the recovery key.
    expect(base64_decode((string) $sentKey))->toContain("\x30")
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->body(), $key)))->toBeEmpty();
    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/recovery-keys/req1/confirm');
});

test('backup:recovery-key says so when the runner made no key, and confirms nothing', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/recovery-keys' => Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 201),
        BACKUPS.'/recovery-keys/req1' => Http::response(['data' => ['id' => 'req1', 'status' => 'failed', 'error' => ['code' => 'destination_denied', 'message' => 'A destination refused the new key.']]]),
    ]);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsOutputToContain('The runner made no recovery key: A destination refused the new key.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/confirm'));
});

test('export names the backup destinations, without their credentials', function (): void {
    $folder = $this->home.'/export';

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/export' => Http::response(['data' => ['files' => ['README.md' => '#'], 'summary' => ['resources' => 1, 'releases' => 0, 'variables' => 0, 'backup_destinations' => ['Primary', 'Bunny DE']]]]),
    ]);

    $this->artisan('export', ['environment' => 'production', '--output' => $folder])
        ->expectsOutputToContain('Backups go to: Primary, Bunny DE. Their credentials stay in your Secret Manager.')
        ->assertSuccessful();
});

test('backup:recovery-key does not confirm a key that was typed back wrong', function (): void {
    $key = 'b3BlbnNlc2FtZS1yZWNvdmVyeS1rZXk';
    $sentKey = null;

    Http::fake(function (Request $request) use (&$sentKey, $key) {
        if ($request->url() === BACKUPS.'/recovery-keys') {
            $sentKey = $request['public_key'];

            return Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 201);
        }

        return str_ends_with($request->url(), '/cli/api/applications')
            ? Http::response(applications())
            : Http::response(['data' => ['id' => 'req1', 'status' => 'ready', 'algorithm' => 'RSA-OAEP-256', 'ciphertext' => encryptForHandover($sentKey, $key)]]);
    });

    mt_srand(11);
    $positions = array_rand(range(0, strlen($key) - 1), 4);
    sort($positions);
    mt_srand(11);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsQuestion('To check you stored it: type characters '.implode(', ', array_map(static fn (int $p): int => $p + 1, $positions)).' of the key, one after the other', '????')
        ->expectsOutputToContain('That does not match.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/confirm'));
});

test('backup:download leaves a file that is there alone when the download fails', function (): void {
    file_put_contents($this->project.'/keep.sql.zst', 'my own file');

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/downloads' => Http::response(['data' => backupOperation('succeeded', ['download' => ['url' => 'https://bucket.s3.fr-par.scw.cloud/dump?X-Amz-Signature=abc', 'expires_at' => '2026-12-02T12:00:00Z']])], 201),
        'https://bucket.s3.fr-par.scw.cloud/*' => Http::response('<Error>Request has expired</Error>', 403),
    ]);

    $this->artisan('backup:download', ['environment' => 'production', '--database' => 'shop-production', '--output' => 'keep.sql.zst'])
        ->expectsOutputToContain('The link may have expired')
        ->assertFailed();

    expect(file_get_contents($this->project.'/keep.sql.zst'))->toBe('my own file')
        ->and(file_exists($this->project.'/keep.sql.zst.part'))->toBeFalse();
});

test('backup:kit fails when a file of the kit cannot be written', function (): void {
    $folder = $this->home.'/kit';
    mkdir($folder.'/RECOVERY.md', 0700, true);

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/kit' => Http::response(['data' => ['files' => ['RECOVERY.md' => '# Recovery']]]),
    ]);

    $this->artisan('backup:kit', ['environment' => 'production', '--output' => $folder])
        ->expectsOutputToContain('The Recovery Kit in '.$folder.' is incomplete.')
        ->assertFailed();
});
