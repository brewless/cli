<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const DESTINATIONS = 'https://acme.brewless.eu/cli/api/backup-destinations';
const DESTINATION_SECRET = 'bunny-secret-never-sent-to-brewless';
const SECRET_MANAGER = 'https://api.scaleway.com/secret-manager/v1beta1/regions/fr-par';

beforeEach(function (): void {
    signedIn();
    project();
    putenv('SCW_SECRET_KEY=scw-secret-key');
});

afterEach(function (): void {
    putenv('SCW_SECRET_KEY');
    putenv('BREWLESS_BACKUP_ACCESS_KEY');
    putenv('BREWLESS_BACKUP_SECRET_KEY');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function destination(array $overrides = []): array
{
    return [
        'id' => '01m9bbb', 'name' => 'Bunny DE', 'kind' => 'bunny', 'role' => 'secondary', 'environment' => null,
        'region' => 'de', 'endpoint' => 'https://storage.bunnycdn.com', 'bucket' => 'acme-backups', 'prefix' => 'shop-production',
        'object_lock' => false, 'lock_mode' => null, 'status' => 'ok', 'checked_at' => '2026-12-02T09:00:00Z', 'last_error' => null,
        'independence' => ['other region', 'other provider'],
        ...$overrides,
    ];
}

test('backup:destination:add writes the credentials into your Secret Manager and tells Brewless only where they are', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DESTINATIONS => Http::response(['data' => destination(['secrets' => [['name' => 'brewless-backup-dest-01m9bbb', 'path' => '/brewless-backup/shop-production', 'region' => 'fr-par', 'project_id' => 'project-1']]])], 201),
        DESTINATIONS.'/01m9bbb/credentials' => Http::response(['data' => destination()]),
        SECRET_MANAGER.'/secrets?*' => Http::response(['secrets' => []]),
        SECRET_MANAGER.'/secrets' => Http::response(['id' => 's9', 'name' => 'brewless-backup-dest-01m9bbb']),
        SECRET_MANAGER.'/secrets/s9/versions' => Http::response(['revision' => 1]),
    ]);

    $this->artisan('backup:destination:add', ['name' => 'Bunny DE', '--kind' => 'bunny', '--bucket' => 'acme-backups', '--environment' => 'production'])
        ->expectsQuestion('Access key of the destination', 'acme-backups')
        ->expectsQuestion('Secret key of the destination', DESTINATION_SECRET)
        ->expectsOutputToContain('Brewless did not see them.')
        ->expectsOutputToContain("brewless backup:destination:test 'Bunny DE'")
        ->expectsOutputToContain('Without Object Lock')
        ->assertSuccessful();

    // The credentials went to Scaleway, with the key of this machine, at the path Brewless named.
    Http::assertSent(fn (Request $request): bool => $request->url() === SECRET_MANAGER.'/secrets' && $request['path'] === '/brewless-backup/shop-production' && $request->header('X-Auth-Token') === ['scw-secret-key']);
    Http::assertSent(fn (Request $request): bool => $request->url() === SECRET_MANAGER.'/secrets/s9/versions'
        && json_decode(base64_decode($request['data']), true) === ['access_key' => 'acme-backups', 'secret_key' => DESTINATION_SECRET]);

    // Brewless got the destination and where its credentials are, never the credentials.
    Http::assertSent(fn (Request $request): bool => $request->url() === DESTINATIONS && $request['endpoint'] === 'https://storage.bunnycdn.com' && $request['path_style'] === true && $request['environment_id'] === 'env1');
    Http::assertSent(fn (Request $request): bool => $request->url() === DESTINATIONS.'/01m9bbb/credentials' && $request['secrets'] === [['project_id' => 'project-1', 'region' => 'fr-par', 'secret_id' => 's9', 'revision' => 1]]);
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'brewless.eu') && str_contains($request->body(), DESTINATION_SECRET)))->toBeEmpty();
});

test('backup:destination:add takes the credentials from the environment in a pipeline and needs a Scaleway key first', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DESTINATIONS => Http::response(['data' => destination(['id' => 'd2', 'name' => 'Hetzner', 'secrets' => [['name' => 'brewless-backup-dest-d2', 'path' => '/brewless-backup/shop-production', 'region' => 'fr-par', 'project_id' => 'project-1']]])], 201),
        DESTINATIONS.'/d2/credentials' => Http::response(['data' => []]),
        SECRET_MANAGER.'/secrets?*' => Http::response(['secrets' => [['id' => 's3', 'name' => 'brewless-backup-dest-d2']]]),
        SECRET_MANAGER.'/secrets/s3/versions' => Http::response(['revision' => 2]),
    ]);

    putenv('BREWLESS_BACKUP_ACCESS_KEY=hetzner-access');
    putenv('BREWLESS_BACKUP_SECRET_KEY=hetzner-secret');

    $this->artisan('backup:destination:add', ['name' => 'Hetzner', '--endpoint' => 'https://fsn1.your-objectstorage.com', '--region' => 'fsn1', '--bucket' => 'acme', '--object-lock' => true])
        ->expectsOutputToContain('Added Hetzner.')
        ->doesntExpectOutputToContain('Without Object Lock')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === DESTINATIONS && $request['environment_id'] === null && $request['object_lock'] === true && $request['kind'] === 's3');

    putenv('SCW_SECRET_KEY');
    putenv('SCW_CONFIG_PATH=/nonexistent');

    $this->artisan('backup:destination:add', ['name' => 'Hetzner', '--endpoint' => 'https://fsn1.your-objectstorage.com', '--region' => 'fsn1', '--bucket' => 'acme'])
        ->expectsOutputToContain('No Scaleway key on this machine.')
        ->assertFailed();

    putenv('SCW_CONFIG_PATH');

    $this->artisan('backup:destination:add', ['name' => 'X', '--endpoint' => 'http://plain.example', '--region' => 'x', '--bucket' => 'b'])
        ->expectsOutputToContain('starting with https://')
        ->assertFailed();
});

test('backup:destination:list shows every destination with what it is independent of', function (): void {
    Http::fake([
        DESTINATIONS => Http::sequence()
            ->push(['data' => [destination(), destination(['id' => 'p1', 'name' => 'Primary', 'kind' => 'scaleway', 'role' => 'primary', 'environment' => 'production', 'region' => 'nl-ams', 'object_lock' => true, 'lock_mode' => 'governance', 'last_error' => 'The key of this destination expires in 7 days.'])]])
            ->push(['data' => []]),
    ]);

    $this->artisan('backup:destination:list')
        ->expectsOutputToContain('every environment')
        ->expectsOutputToContain('governance')
        ->expectsOutputToContain('expires in 7 days')
        ->assertSuccessful();

    $this->artisan('backup:destination:list')->expectsOutputToContain('No backup destination yet.')->assertSuccessful();
});

test('backup:destination:test runs the test in your account and shows what the destination can do', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DESTINATIONS => Http::response(['data' => [destination()]]),
        DESTINATIONS.'/01m9bbb/tests' => Http::response(['data' => ['id' => 't1', 'status' => 'pending']], 201),
        DESTINATIONS.'/01m9bbb/tests/t1' => Http::sequence()
            ->push(['data' => ['id' => 't1', 'status' => 'pending']])
            ->push(['data' => ['id' => 't1', 'status' => 'passed', 'capabilities' => ['put' => true, 'get' => true, 'list' => true, 'delete' => true, 'versioning' => false, 'object_lock' => false, 'lock_mode' => null, 'multipart' => true]]]),
    ]);

    $this->artisan('backup:destination:test', ['name' => 'Bunny DE'])
        ->expectsOutputToContain('Multipart uploads')
        ->expectsOutputToContain('Bunny DE works. It has no Object Lock')
        ->assertSuccessful();

    $this->artisan('backup:destination:test', ['name' => 'Nowhere'])->expectsOutputToContain('There is no backup destination "Nowhere".')->assertFailed();
});

test('backup:destination:test fails with the error of the runner', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DESTINATIONS => Http::response(['data' => [destination(), destination(['id' => 'x2', 'environment' => 'staging'])]]),
        DESTINATIONS.'/01m9bbb/tests' => Http::response(['data' => ['id' => 't1', 'status' => 'failed', 'capabilities' => ['put' => false], 'error' => ['code' => 'destination_denied', 'message' => 'The key may not write to acme-backups.']]], 201),
    ]);

    $this->artisan('backup:destination:test', ['name' => 'Bunny DE'])->expectsOutputToContain('Say which environment with --environment.')->assertFailed();

    $this->artisan('backup:destination:test', ['name' => 'Bunny DE', '--environment' => 'production'])
        ->expectsOutputToContain('Bunny DE did not pass: The key may not write to acme-backups.')
        ->assertFailed();

    Http::assertSent(fn (Request $request): bool => $request->url() === DESTINATIONS.'/01m9bbb/tests' && $request['environment_id'] === 'env1');
});
