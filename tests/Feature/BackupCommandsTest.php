<?php

declare(strict_types=1);

use App\Support\Crypto\Hpke;
use App\Support\RecoveryKeyPair;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    signedIn();
    project();
});

const BACKUPS = 'https://acme.brewless.eu/cli/api/environments/env1/backups';
const RESTORES = 'https://acme.brewless.eu/cli/api/environments/env1/backup-restores';
const RESTORE = 'https://acme.brewless.eu/cli/api/backup-restores/rs1';
const KIT = 'https://acme.brewless.eu/cli/api/environments/env1/recovery-kit';

/**
 * A run as the history and the recovery points list it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function backupRun(string $status, array $overrides = []): array
{
    return [
        'id' => '01run', 'run_id' => '59ee', 'job_run_id' => 'job-1', 'kind' => 'backup', 'trigger' => 'schedule', 'status' => $status,
        'started_at' => '2026-12-02T02:30:01Z', 'finished_at' => '2026-12-02T02:41:12Z', 'bytes_read' => 4194304, 'bytes_added' => 2097152,
        'items' => 3, 'error_code' => null, 'error_message' => null,
        ...$overrides,
    ];
}

/**
 * The Backups tab of production as Brewless answers it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function backupStatus(array $overrides = []): array
{
    return [
        'policy' => [
            'enabled' => true, 'schedule' => ['kind' => 'daily', 'at' => '03:30'], 'timezone' => 'Europe/Amsterdam',
            'retention' => ['last' => 3, 'hourly' => 0, 'daily' => 30, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0],
            'include_secrets' => true, 'lock_mode' => 'governance',
        ],
        'setup' => ['status' => 'active', 'last_success_at' => '2026-12-02T02:41:12Z', 'overdue_since' => null],
        'protection' => ['level' => 'partial', 'reasons' => ['unsupported_items']],
        'estimate' => ['total' => 120],
        'recovery_key' => ['confirmed_at' => '2026-12-01T10:00:00Z', 'needed' => false, 'waiting' => null],
        'items' => [
            ['id' => '01dbitem', 'name' => 'shop-production', 'kind' => 'serverless_database', 'state' => 'protected', 'reason' => null],
            ['id' => '01bucket', 'name' => 'shop-files', 'kind' => 'bucket', 'state' => 'protected', 'reason' => null],
            ['id' => '01cache', 'name' => 'shop-cache', 'kind' => 'cache', 'state' => 'unsupported', 'reason' => 'no_export_api'],
        ],
        'destinations' => [['id' => 'd1', 'name' => 'primary', 'role' => 'primary', 'kind' => 'scaleway', 'region' => 'nl-ams', 'status' => 'ok']],
        'recovery_points' => [backupRun('successful')],
        'history' => [backupRun('successful')],
        ...$overrides,
    ];
}

/**
 * A restore as Brewless answers it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function backupRestore(string $status, array $overrides = []): array
{
    return [
        'id' => 'rs1', 'type' => 'database_new', 'status' => $status, 'point' => '59ee', 'item' => ['id' => '01dbitem', 'name' => 'shop-production'],
        'target' => ['kind' => 'database', 'name' => 'shop-production-restore-2612021200', 'new' => true],
        'bytes' => null, 'warnings' => [], 'download_available' => false, 'can_switch_over' => $status === 'completed',
        'error_message' => null,
        'operation' => ['id' => 'op1', 'status' => $status === 'completed' ? 'succeeded' : 'running', 'steps' => [['name' => 'Restored from the snapshot', 'status' => $status === 'completed' ? 'succeeded' : 'pending']]],
        ...$overrides,
    ];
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

test('backup:status shows the last run, what is protected and where it goes', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
    ]);

    $this->artisan('backup:status', ['environment' => 'production'])
        ->expectsOutputToContain('partly protected')
        ->expectsOutputToContain('daily at 03:30 (Europe/Amsterdam)')
        ->expectsOutputToContain('3 last, 30 daily')
        ->expectsOutputToContain('governance')
        ->expectsOutputToContain('about €1.20 a month')
        ->expectsOutputToContain('unsupported (no_export_api)')
        ->expectsOutputToContain('Some items cannot be backed up yet.')
        ->assertSuccessful();
});

test('backup:status fails when the backups are overdue or the last run failed, and says when they are off', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::sequence()
            ->push(['data' => backupStatus(['setup' => ['status' => 'active', 'last_success_at' => null, 'overdue_since' => '2026-12-02T06:00:00Z']])])
            ->push(['data' => backupStatus(['history' => [backupRun('failed', ['error_message' => 'The runner may not read shop-files.'])]])])
            ->push(['data' => backupStatus(['protection' => ['level' => 'off', 'reasons' => ['disabled', 'not_set_up']]])]),
    ]);

    $this->artisan('backup:status', ['environment' => 'production'])->expectsOutputToContain('are overdue')->assertFailed();
    $this->artisan('backup:status', ['environment' => 'production'])->expectsOutputToContain('The runner may not read shop-files.')->assertFailed();
    $this->artisan('backup:status', ['environment' => 'production'])->expectsOutputToContain('Backups by Brewless are off for production.')->assertSuccessful();
});

test('backup:list shows the recovery points, newest first', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::sequence()
            ->push(['data' => backupStatus(['recovery_points' => [backupRun('successful'), backupRun('partial', ['run_id' => '41ab'])]])])
            ->push(['data' => backupStatus(['recovery_points' => []])]),
    ]);

    $this->artisan('backup:list', ['environment' => 'production'])
        ->expectsOutputToContain('41ab')
        ->expectsOutputToContain('Kept at: primary')
        ->assertSuccessful();

    $this->artisan('backup:list', ['environment' => 'production'])->expectsOutputToContain('has no recovery point yet')->assertSuccessful();
});

test('backup:run starts a backup, and with --wait follows its run to the end', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/runs' => Http::response(['data' => ['job_run_id' => 'job-2']], 202),
        BACKUPS => Http::sequence()
            // The runner has not reported yet: only an older run is there.
            ->push(['data' => backupStatus()])
            ->push(['data' => backupStatus(['history' => [backupRun('running', ['job_run_id' => 'job-2']), backupRun('successful')]])])
            ->push(['data' => backupStatus(['history' => [backupRun('partial', ['job_run_id' => 'job-2', 'error_message' => 'shop-files: the runner may not read this bucket.']), backupRun('successful')]])]),
    ]);

    $this->artisan('backup:run', ['environment' => 'production'])->expectsOutputToContain('Follow it with: brewless backup:status production')->assertSuccessful();

    $this->artisan('backup:run', ['environment' => 'production', '--wait' => true])
        ->expectsOutputToContain('waiting to start')
        ->expectsOutputToContain('running')
        ->expectsOutputToContain('partial: at least one item failed')
        ->expectsOutputToContain('the runner may not read this bucket')
        ->assertFailed();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/runs' && $request->method() === 'POST');
});

test('backup:run --wait says so when another run was already under way', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/runs' => Http::response(['data' => ['job_run_id' => 'job-3']], 202),
        // The overlap guard refused it: Brewless records it as successful, with refused_overlap.
        BACKUPS => Http::response(['data' => backupStatus(['history' => [backupRun('successful', ['job_run_id' => 'job-3', 'error_code' => 'refused_overlap'])]])]),
    ]);

    $this->artisan('backup:run', ['environment' => 'production', '--wait' => true])
        ->expectsOutputToContain('was already running, so this one did not start')
        ->assertSuccessful();
});

test('backup:restore restores the newest point into a new database by default and never asks to overwrite', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
        RESTORES => Http::response(['data' => backupRestore('queued')], 201),
        RESTORE => Http::sequence()->push(['data' => backupRestore('running')])->push(['data' => backupRestore('completed')]),
    ]);

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production'])
        ->expectsOutputToContain('as of 59ee into a new database. Production is not touched.')
        ->expectsOutputToContain('Restored from the snapshot')
        ->expectsOutputToContain('Restored into: shop-production-restore-2612021200')
        ->expectsOutputToContain('from the Backups tab in the console')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === RESTORES
        && $request['type'] === 'database_new' && $request['item'] === '01dbitem' && $request['point'] === '59ee'
        && ! isset($request['confirm']) && str_starts_with($request['key'], 'cli-'));
});

test('backup:restore overwrites only after the name is typed twice, or given to --force', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
        RESTORES => Http::response(['data' => backupRestore('awaiting_confirmation', ['type' => 'database_existing'])], 202),
        RESTORE.'/confirm' => Http::response(['data' => backupRestore('running', ['type' => 'database_existing'])]),
        RESTORE => Http::response(['data' => backupRestore('completed', ['type' => 'database_existing', 'can_switch_over' => false])]),
    ]);

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-production'])
        ->expectsOutputToContain('What changed since that point is lost.')
        ->expectsQuestion('Type the name of the database to overwrite it', 'shop')
        ->expectsOutputToContain('Nothing was restored.')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request->url() === RESTORES);

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-production'])
        ->expectsQuestion('Type the name of the database to overwrite it', 'shop-production')
        ->expectsQuestion('Type the name once more to start the overwrite', 'shop-production')
        ->expectsOutputToContain('The restore is done.')
        ->assertSuccessful();

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-production', '--force' => 'shop-staging'])
        ->expectsOutputToContain('but the restore overwrites shop-production')
        ->assertFailed();

    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-production', '--force' => 'shop-production'])
        ->expectsOutputToContain('The restore is done.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === RESTORES && $request['type'] === 'database_existing' && $request['confirm'] === 'shop-production');
    Http::assertSent(fn (Request $request): bool => $request->url() === RESTORE.'/confirm' && $request['confirm'] === 'shop-production');
});

test('backup:restore wants one thing to restore into a new or its own resource, and passes on a failed restore', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
        RESTORES => Http::response(['data' => backupRestore('failed', ['type' => 'files', 'error_message' => 'The recovery point is not at that destination.'])], 201),
    ]);

    $this->artisan('backup:restore', ['environment' => 'production'])->expectsOutputToContain('--database=<name> or --bucket=<name>')->assertFailed();
    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'a', '--path' => ['x']])->expectsOutputToContain('a database is restored whole')->assertFailed();
    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'shop-production', '--to' => 'shop-staging'])->expectsOutputToContain('never into another one')->assertFailed();
    $this->artisan('backup:restore', ['environment' => 'production', '--bucket' => 'shop-files', '--to' => 'shop-files'])->expectsOutputToContain('give --path and --prefix=<folder>')->assertFailed();
    $this->artisan('backup:restore', ['environment' => 'production', '--database' => 'nothing-here'])->expectsOutputToContain('have no database called nothing-here')->assertFailed();

    $this->artisan('backup:restore', ['environment' => 'production', '--bucket' => 'shop-files', '--path' => ['invoices/'], '--to' => 'shop-files', '--prefix' => 'restored', '--point' => 'run:41ab'])
        ->expectsOutputToContain('not at that destination')
        ->assertFailed();

    Http::assertSent(fn (Request $request): bool => $request->url() === RESTORES && $request['type'] === 'files' && $request['item'] === '01bucket'
        && $request['paths'] === ['invoices/'] && $request['point'] === '41ab' && $request['target'] === ['prefix' => 'restored', 'same_bucket' => true]);
});

test('backup:download saves the dump from the link into your own bucket, or only prints it', function (): void {
    $link = 'https://brewless-restore-1f116b86341d-fr-par.s3.fr-par.scw.cloud/restores/shop-production.sql.zst?X-Amz-Signature=abc';

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
        RESTORES => Http::response(['data' => backupRestore('completed', ['type' => 'database_download', 'target' => ['kind' => 'download', 'key' => 'restores/rs1/shop-production.sql.zst'], 'bytes' => 2097152, 'download_available' => true])], 201),
        RESTORE.'/download' => Http::response(['data' => ['url' => $link, 'expires_at' => '2026-12-02T12:00:00Z']]),
        'https://brewless-restore-1f116b86341d-fr-par.s3.fr-par.scw.cloud/*' => Http::response('dump-bytes'),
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

    Http::assertSent(fn (Request $request): bool => $request->url() === RESTORES && $request['type'] === 'database_download' && $request['item'] === '01dbitem');
    Http::assertSent(fn (Request $request): bool => $request->url() === RESTORES && $request['type'] === 'file_download' && $request['item'] === '01bucket' && $request['paths'] === ['invoices/1.pdf']);
    $this->artisan('backup:download', ['environment' => 'production'])->expectsOutputToContain('--database=<name> or --path=<key>')->assertFailed();
});

test('backup:download leaves a file that is there alone when the download fails', function (): void {
    file_put_contents($this->project.'/keep.sql.zst', 'my own file');

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
        RESTORES => Http::response(['data' => backupRestore('completed', ['type' => 'database_download', 'download_available' => true])], 201),
        RESTORE.'/download' => Http::response(['data' => ['url' => 'https://bucket.s3.fr-par.scw.cloud/dump?X-Amz-Signature=abc', 'expires_at' => '2026-12-02T12:00:00Z']]),
        'https://bucket.s3.fr-par.scw.cloud/*' => Http::response('<Error>Request has expired</Error>', 403),
    ]);

    $this->artisan('backup:download', ['environment' => 'production', '--database' => 'shop-production', '--output' => 'keep.sql.zst'])
        ->expectsOutputToContain('The link may have expired')
        ->assertFailed();

    expect(file_get_contents($this->project.'/keep.sql.zst'))->toBe('my own file')
        ->and(file_exists($this->project.'/keep.sql.zst.part'))->toBeFalse();
});

test('backup:kit saves the Recovery Kit as a zip, and says when there is none yet', function (): void {
    $zip = $this->home.'/kit.zip';

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        KIT => Http::sequence()
            ->push(['data' => ['available' => true, 'hash' => 'sha256:1', 'downloaded_hash' => null, 'downloaded_at' => null, 'changed' => true]])
            ->push(['data' => ['available' => false, 'hash' => null, 'downloaded_hash' => null, 'downloaded_at' => null, 'changed' => false]]),
        KIT.'/download' => Http::response('PK-zip-bytes', 200, ['Content-Type' => 'application/zip', 'X-Recovery-Kit-Hash' => 'sha256:1']),
    ]);

    $this->artisan('backup:kit', ['environment' => 'production', '--output' => $zip])
        ->expectsOutputToContain('(sha256:1)')
        ->expectsOutputToContain('It holds no key')
        ->assertSuccessful();

    expect(File::get($zip))->toBe('PK-zip-bytes')
        ->and(substr(sprintf('%o', fileperms($zip)), -4))->toBe('0600');

    $this->artisan('backup:kit', ['environment' => 'production'])->expectsOutputToContain('after the first successful backup')->assertFailed();
});

test('backup:kit leaves a zip that is there alone when Brewless refuses the download', function (): void {
    $zip = $this->home.'/kit.zip';
    file_put_contents($zip, 'older kit');

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        KIT => Http::response(['data' => ['available' => true]]),
        KIT.'/download' => Http::response(['message' => 'This action is unauthorized.'], 403),
    ]);

    $this->artisan('backup:kit', ['environment' => 'production', '--output' => $zip])->assertFailed();

    expect(File::get($zip))->toBe('older kit')
        ->and(file_exists($zip.'.part'))->toBeFalse();
});

test('backup:recovery-key decrypts the handover on this machine, asks part of it back and confirms', function (): void {
    $key = 'Zm9vYmFyYmF6cXV4LWNvcnJlY3QtaG9yc2U';
    $sentKey = null;

    Http::fake(function (Request $request) use (&$sentKey, $key) {
        return match (true) {
            str_ends_with($request->url(), '/cli/api/applications') => Http::response(applications()),
            $request->url() === BACKUPS => Http::response(['data' => backupStatus()]),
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
    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/recovery-keys' && $request['algorithm'] === 'RSA-OAEP-256');
    expect(base64_decode((string) $sentKey))->toContain("\x30")
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->body(), $key)))->toBeEmpty();
    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/recovery-keys/req1/confirm');
});

test('backup:recovery-key makes a post-quantum key pair when the runner prefers HPKE, and opens what it seals', function (): void {
    $key = 'cG9zdC1xdWFudHVtLXJlY292ZXJ5LWtleQ';
    $sent = null;

    Http::fake(function (Request $request) use (&$sent, $key) {
        return match (true) {
            str_ends_with($request->url(), '/cli/api/applications') => Http::response(applications()),
            $request->url() === BACKUPS => Http::response(['data' => backupStatus(['recovery_key' => ['confirmed_at' => null, 'needed' => true, 'waiting' => null, 'algorithm' => 'HPKE-MLKEM768X25519']])]),
            $request->url() === BACKUPS.'/recovery-keys' => (function () use ($request, &$sent) {
                $sent = $request->data();

                return Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 201);
            })(),
            // What the runner does: HPKE base mode to the X-Wing public key.
            $request->url() === BACKUPS.'/recovery-keys/req1' => Http::response(['data' => ['id' => 'req1', 'status' => 'ready', 'algorithm' => 'HPKE-MLKEM768X25519',
                'ciphertext' => base64_encode(Hpke::seal((string) base64_decode((string) $sent['public_key'], true), $key, 'brewless recovery key'))]]),
            $request->url() === BACKUPS.'/recovery-keys/req1/confirm' => Http::response(['data' => ['confirmed_at' => '2026-12-02T10:00:00Z']]),
        };
    });

    mt_srand(3);
    $positions = array_rand(range(0, strlen($key) - 1), 4);
    sort($positions);
    mt_srand(3);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsOutputToContain($key)
        ->expectsQuestion('To check you stored it: type characters '.implode(', ', array_map(static fn (int $p): int => $p + 1, $positions)).' of the key, one after the other', implode('', array_map(static fn (int $p): string => $key[$p], $positions)))
        ->expectsOutputToContain('Recovery key confirmed.')
        ->assertSuccessful();

    expect($sent['algorithm'])->toBe('HPKE-MLKEM768X25519')
        ->and(strlen((string) base64_decode((string) $sent['public_key'], true)))->toBe(1216)
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->body(), $key)))->toBeEmpty();
});

test('backup:recovery-key refuses a handover encrypted for another key pair than the one it sent', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus(['recovery_key' => ['confirmed_at' => null, 'needed' => true, 'waiting' => null, 'algorithm' => 'HPKE-MLKEM768X25519']])]),
        BACKUPS.'/recovery-keys' => Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 201),
        BACKUPS.'/recovery-keys/req1' => Http::response(['data' => ['id' => 'req1', 'status' => 'ready', 'algorithm' => 'RSA-OAEP-256', 'ciphertext' => base64_encode('x')]]),
    ]);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsOutputToContain('not for the HPKE-MLKEM768X25519 key this machine sent')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/confirm'));
});

test('backup:recovery-key asks to update the client when the runner prefers an algorithm it does not know', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus(['recovery_key' => ['confirmed_at' => null, 'needed' => true, 'waiting' => null, 'algorithm' => 'HPKE-SOMETHING-NEWER']])]),
    ]);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsOutputToContain('Update it: composer global update brewless/cli')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/recovery-keys'));
});

test('backup:recovery-key says so when the runner made no key, and confirms nothing', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
        BACKUPS.'/recovery-keys' => Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 201),
        BACKUPS.'/recovery-keys/req1' => Http::response(['data' => ['id' => 'req1', 'status' => 'expired']]),
    ]);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsOutputToContain('The runner made no recovery key in time.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/confirm'));
});

test('backup:recovery-key does not confirm a key that was typed back wrong', function (): void {
    $key = 'b3BlbnNlc2FtZS1yZWNvdmVyeS1rZXk';
    $sentKey = null;

    Http::fake(function (Request $request) use (&$sentKey, $key) {
        if ($request->url() === BACKUPS.'/recovery-keys') {
            $sentKey = $request['public_key'];

            return Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 201);
        }

        return match ($request->url()) {
            BACKUPS => Http::response(['data' => backupStatus()]),
            BACKUPS.'/recovery-keys/req1' => Http::response(['data' => ['id' => 'req1', 'status' => 'ready', 'algorithm' => 'RSA-OAEP-256', 'ciphertext' => encryptForHandover($sentKey, $key)]]),
            default => Http::response(applications()),
        };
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

test('backup:recovery-key asks for the mailed code when Brewless wants to know it is you, then asks for the key again', function (): void {
    $key = 'Y29uZmlybWVkLWl0LWlzLXlvdS1rZXk';
    $sentKey = null;
    $asked = 0;
    $codes = [];

    Http::fake(function (Request $request) use (&$sentKey, &$asked, &$codes, $key) {
        return match (true) {
            str_ends_with($request->url(), '/cli/api/applications') => Http::response(applications()),
            $request->url() === BACKUPS => Http::response(['data' => backupStatus()]),
            $request->url() === BACKUPS.'/recovery-keys' => (function () use ($request, &$sentKey, &$asked) {
                $asked++;
                $sentKey = $request['public_key'];

                // The first time without a recent confirmation, as Brewless answers it.
                return $asked === 1
                    ? Http::response(['message' => 'Confirm that it is you first.', 'code' => 'reauthentication_required'], 403)
                    : Http::response(['data' => ['id' => 'req1', 'status' => 'pending']], 202);
            })(),
            $request->url() === 'https://acme.brewless.eu/cli/api/reauthentication' => Http::response(['data' => ['message' => 'Sent.', 'expires_at' => '2026-12-02T10:10:00Z']], 202),
            $request->url() === 'https://acme.brewless.eu/cli/api/reauthentication/confirm' => (function () use ($request, &$codes) {
                $codes[] = $request['code'];

                return $request['code'] === '123456'
                    ? Http::response(['data' => ['message' => 'Confirmed.', 'valid_until' => '2026-12-02T10:20:00Z']])
                    : Http::response(['message' => 'That code is not right.', 'errors' => ['code' => ['That code is not right.']]], 422);
            })(),
            $request->url() === BACKUPS.'/recovery-keys/req1' => Http::response(['data' => ['id' => 'req1', 'status' => 'ready', 'algorithm' => 'RSA-OAEP-256', 'ciphertext' => encryptForHandover($sentKey, $key)]]),
            $request->url() === BACKUPS.'/recovery-keys/req1/confirm' => Http::response(['data' => ['confirmed_at' => '2026-12-02T10:00:00Z']]),
        };
    });

    mt_srand(5);
    $positions = array_rand(range(0, strlen($key) - 1), 4);
    sort($positions);
    mt_srand(5);

    $this->artisan('backup:recovery-key', ['environment' => 'production'])
        ->expectsOutputToContain('Brewless mailed you a six-digit code')
        ->expectsQuestion('Code from the mail', '000000')
        ->expectsOutputToContain('That code is not right.')
        ->expectsQuestion('Code from the mail', '123456')
        ->expectsOutputToContain($key)
        ->expectsQuestion('To check you stored it: type characters '.implode(', ', array_map(static fn (int $p): int => $p + 1, $positions)).' of the key, one after the other', implode('', array_map(static fn (int $p): string => $key[$p], $positions)))
        ->expectsOutputToContain('Recovery key confirmed.')
        ->assertSuccessful();

    expect($asked)->toBe(2)
        ->and($codes)->toBe(['000000', '123456']);
});

test('backup:recovery-key without interaction says how to confirm it is you, and asks for no code', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS => Http::response(['data' => backupStatus()]),
        BACKUPS.'/recovery-keys' => Http::response(['message' => 'Confirm that it is you first.', 'code' => 'reauthentication_required'], 403),
    ]);

    $this->artisan('backup:recovery-key', ['environment' => 'production', '--no-interaction' => true])
        ->expectsOutputToContain('Run the command again without --no-interaction.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/reauthentication'));
});

const APPLICATION_BACKUPS = 'https://acme.brewless.eu/cli/api/applications/app1/backups';

/**
 * @return array<string, mixed>
 */
function applicationBackups(?bool $enabled): array
{
    return ['data' => [
        'enabled' => $enabled,
        'can_manage' => true,
        'environments' => [
            ['id' => 'env1', 'name' => 'Production', 'kind' => 'production', 'enabled' => $enabled === true, 'source' => $enabled === null ? 'default' : 'application'],
            ['id' => 'env2', 'name' => 'Staging', 'kind' => 'staging', 'enabled' => false, 'source' => $enabled === null ? 'default' : 'application'],
        ],
    ]];
}

test('backup:switch on switches on the production of the application, and says a test environment stays off', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        APPLICATION_BACKUPS => Http::response(applicationBackups(true)),
    ]);

    $this->artisan('backup:switch', ['state' => 'on'])
        ->expectsOutputToContain('Backups are on for the production environments of shop')
        ->expectsOutputToContain('Production')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request->url() === APPLICATION_BACKUPS && $request['enabled'] === true);
});

test('backup:switch without a state only shows the switch', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        APPLICATION_BACKUPS => Http::response(applicationBackups(null)),
    ]);

    $this->artisan('backup:switch')
        ->expectsOutputToContain('no choice (backups are off by default)')
        ->expectsOutputToContain('off by default')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
});

test('backup:switch off asks for the mailed code when Brewless wants it, then switches off', function (): void {
    $patches = 0;
    Http::fake(function (Request $request) use (&$patches) {
        return match (true) {
            str_ends_with($request->url(), '/cli/api/applications') => Http::response(applications()),
            $request->url() === APPLICATION_BACKUPS && $request->method() === 'PATCH' => ++$patches === 1
                ? Http::response(['message' => 'Confirm that it is you first.', 'code' => 'reauthentication_required'], 403)
                : Http::response(applicationBackups(false)),
            $request->url() === 'https://acme.brewless.eu/cli/api/reauthentication' => Http::response(['data' => ['message' => 'Sent.', 'expires_at' => '2026-12-02T10:10:00Z']], 202),
            $request->url() === 'https://acme.brewless.eu/cli/api/reauthentication/confirm' => Http::response(['data' => ['confirmed_until' => '2026-12-02T10:10:00Z']]),
            default => Http::response([], 404),
        };
    });

    $this->artisan('backup:switch', ['state' => 'off'])
        ->expectsQuestion('Code from the mail', '123456')
        ->expectsOutputToContain('Backups are off for shop')
        ->assertSuccessful();

    expect($patches)->toBe(2);
});

test('backup:switch refuses anything but on or off', function (): void {
    $this->artisan('backup:switch', ['state' => 'maybe'])->assertFailed();
});

/**
 * A restore test as Brewless answers it (BL-402).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function restoreTest(string $status, array $overrides = []): array
{
    return [
        'id' => 'rt1', 'point' => '59ee', 'trigger' => 'cli', 'status' => $status, 'status_label' => $status, 'estimate_cents' => 46,
        'items' => [], 'started_at' => null, 'finished_at' => null, 'error_code' => null, 'error_message' => null,
        ...$overrides,
    ];
}

test('backup:test starts a restore test from the command line and says what it may cost', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/restore-tests' => Http::response(['data' => restoreTest('queued')], 202),
    ]);

    $this->artisan('backup:test', ['environment' => 'production'])
        ->expectsOutputToContain('A restore test of production was started')
        ->expectsOutputToContain('at most € 0.46')
        ->expectsOutputToContain('Follow it with: brewless backup:status production')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === BACKUPS.'/restore-tests' && $request->method() === 'POST' && $request['source'] === 'cli');
});

test('backup:test --wait follows the test and shows what every check found, failing when a check failed', function (): void {
    $items = [
        ['id' => '01dbitem', 'kind' => 'serverless_database', 'name' => 'shop-production', 'status' => 'failed', 'checks' => [
            ['name' => 'restore', 'status' => 'passed', 'expected' => null, 'actual' => null, 'tables' => [], 'reason' => null],
            ['name' => 'tables', 'status' => 'failed', 'expected' => 24, 'actual' => 23, 'tables' => ['migrations'], 'reason' => null],
        ]],
        ['id' => '01bucket', 'kind' => 'bucket', 'name' => 'shop-files', 'status' => 'passed', 'checks' => [
            ['name' => 'sample', 'status' => 'passed', 'expected' => 20, 'actual' => 20, 'tables' => [], 'reason' => 'checksum'],
        ]],
    ];
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/restore-tests' => Http::response(['data' => restoreTest('queued')], 202),
        BACKUPS => Http::sequence()
            ->push(['data' => backupStatus(['restore_tests' => [restoreTest('running')]])])
            ->push(['data' => backupStatus(['restore_tests' => [restoreTest('partial', ['items' => $items])]])]),
    ]);

    $this->artisan('backup:test', ['environment' => 'production', '--wait' => true])
        ->expectsOutputToContain('waiting to start')
        ->expectsOutputToContain('loading and checking')
        ->expectsOutputToContain('partial: at least one check failed')
        ->expectsOutputToContain('tables (23 of 24; not right: migrations)')
        ->expectsOutputToContain('objects read back (20 of 20; checksum)')
        ->assertFailed();
});

test('backup:test --wait succeeds when the restore was checked', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/restore-tests' => Http::response(['data' => restoreTest('queued')], 202),
        BACKUPS => Http::response(['data' => backupStatus(['restore_tests' => [restoreTest('verified')]])]),
    ]);

    $this->artisan('backup:test', ['environment' => 'production', '--wait' => true])
        ->expectsOutputToContain('restore checked')
        ->assertSuccessful();
});

test('backup:test passes on why Brewless refused the test', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        BACKUPS.'/restore-tests' => Http::response(['message' => 'A restore or restore test of this environment is still under way. Wait for it to finish first.', 'errors' => ['environment' => ['A restore or restore test of this environment is still under way. Wait for it to finish first.']]], 422),
    ]);

    $this->artisan('backup:test', ['environment' => 'production'])
        ->expectsOutputToContain('still under way')
        ->assertFailed();
});
