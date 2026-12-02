<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const ORGANISATION_BACKUPS = 'https://acme.brewless.eu/cli/api/backups';
const DESTINATIONS = 'https://acme.brewless.eu/cli/api/backups/destinations';

beforeEach(function (): void {
    signedIn();
    project();
});

afterEach(function (): void {
    putenv('BREWLESS_BACKUP_ACCESS_KEY');
    putenv('BREWLESS_BACKUP_SECRET_KEY');
});

/**
 * A destination as the organisation's backup page lists it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function destination(array $overrides = []): array
{
    return [
        'id' => '01m9bbb', 'name' => 'bunny-de', 'kind' => 'bunny', 'kind_label' => 'bunny.net', 'role' => 'secondary',
        'region' => 'de', 'endpoint' => 'https://storage.bunnycdn.com', 'bucket' => 'acme-backups', 'prefix' => null,
        'path_style' => true, 'tls_verify' => true, 'object_lock' => false, 'lock_mode' => null, 'lock_days' => null,
        'capabilities' => [], 'status' => 'untested', 'checked_at' => null, 'last_error' => null,
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $destinations
 * @return array<string, mixed>
 */
function organisationBackups(array $destinations): array
{
    return ['data' => ['environments' => [], 'defaults' => [], 'brewless_defaults' => [], 'destinations' => $destinations, 'can_manage' => true]];
}

test('backup:destination:add sends the destination with its key, asked without echo', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DESTINATIONS => Http::response(['data' => destination()], 201),
    ]);

    $this->artisan('backup:destination:add', ['name' => 'bunny-de', '--kind' => 'bunny', '--bucket' => 'acme-backups'])
        ->expectsQuestion('Access key of the destination', 'acme-backups')
        ->expectsQuestion('Secret key of the destination', 'bunny-secret')
        ->expectsOutputToContain('Added bunny-de.')
        ->expectsOutputToContain("brewless backup:destination:test 'bunny-de'")
        ->expectsOutputToContain('Without Object Lock')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === DESTINATIONS && $request['endpoint'] === 'https://storage.bunnycdn.com'
        && $request['region'] === 'de' && $request['path_style'] === true && $request['access_key'] === 'acme-backups' && $request['secret_key'] === 'bunny-secret');
});

test('backup:destination:add takes the key from the environment in a pipeline, and wants an https endpoint', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DESTINATIONS => Http::response(['data' => destination(['id' => 'd2', 'name' => 'hetzner', 'kind' => 's3', 'object_lock' => true])], 201),
    ]);

    putenv('BREWLESS_BACKUP_ACCESS_KEY=hetzner-access');
    putenv('BREWLESS_BACKUP_SECRET_KEY=hetzner-secret');

    $this->artisan('backup:destination:add', ['name' => 'hetzner', '--endpoint' => 'https://fsn1.your-objectstorage.com', '--region' => 'fsn1', '--bucket' => 'acme', '--object-lock' => true])
        ->expectsOutputToContain('Added hetzner.')
        ->doesntExpectOutputToContain('Without Object Lock')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === DESTINATIONS && $request['object_lock'] === true && $request['kind'] === 's3' && $request['secret_key'] === 'hetzner-secret');

    $this->artisan('backup:destination:add', ['name' => 'x', '--endpoint' => 'http://plain.example', '--region' => 'x', '--bucket' => 'b'])
        ->expectsOutputToContain('starting with https://')
        ->assertFailed();
});

test('backup:destination:list shows the organisation\'s destinations and their last test', function (): void {
    Http::fake([
        ORGANISATION_BACKUPS => Http::sequence()
            ->push(organisationBackups([destination(['object_lock' => true, 'lock_mode' => 'governance', 'status' => 'failed', 'last_error' => 'destination_denied'])]))
            ->push(organisationBackups([])),
    ]);

    $this->artisan('backup:destination:list')
        ->expectsOutputToContain('governance')
        ->expectsOutputToContain('bunny-de: destination_denied')
        ->assertSuccessful();

    $this->artisan('backup:destination:list')->expectsOutputToContain('No second backup destination yet.')->assertSuccessful();
});

test('backup:destination:test runs the test in your account and shows what the destination can do', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        ORGANISATION_BACKUPS => Http::sequence()
            ->push(organisationBackups([destination()]))
            ->push(organisationBackups([destination(['status' => 'testing'])]))
            ->push(organisationBackups([destination(['status' => 'ok', 'capabilities' => ['put' => true, 'get' => true, 'list' => true, 'delete' => true, 'versioning' => false, 'object_lock' => false, 'multipart' => true]])])),
        DESTINATIONS.'/01m9bbb/test' => Http::response(['data' => ['request' => 'req1', 'destination' => destination(['status' => 'testing'])]], 202),
    ]);

    $this->artisan('backup:destination:test', ['name' => 'bunny-de'])
        ->expectsOutputToContain('Multipart uploads')
        ->expectsOutputToContain('bunny-de works. It has no Object Lock')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === DESTINATIONS.'/01m9bbb/test' && $request->method() === 'POST');
});

test('backup:destination:test fails with the error of the runner, and on a name it does not know', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        ORGANISATION_BACKUPS => Http::response(organisationBackups([destination(['status' => 'failed', 'capabilities' => ['put' => false], 'last_error' => 'destination_denied'])])),
        DESTINATIONS.'/01m9bbb/test' => Http::response(['data' => ['request' => 'req1', 'destination' => destination(['status' => 'testing'])]], 202),
    ]);

    $this->artisan('backup:destination:test', ['name' => 'bunny-de'])
        ->expectsOutputToContain('bunny-de did not pass: destination_denied')
        ->assertFailed();

    $this->artisan('backup:destination:test', ['name' => 'nowhere'])->expectsOutputToContain('There is no backup destination "nowhere".')->assertFailed();
});
