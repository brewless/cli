<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    signedIn();
    project();
});

const DR_PLAN = 'https://acme.brewless.eu/cli/api/environments/env1/disaster-recovery/plan*';
const DR_RUN = 'https://acme.brewless.eu/cli/api/environments/env1/disaster-recovery/run';
const DR_OPERATION = 'https://acme.brewless.eu/cli/api/operations/op1';

/**
 * The plan as Brewless answers it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function drPlan(array $overrides = []): array
{
    return [
        'environment' => ['id' => 'env1', 'name' => 'Production', 'application' => 'shop'],
        'source_region' => 'fr-par',
        'target_region' => 'pl-waw',
        'point' => ['run_id' => '59ee', 'at' => '2026-12-02T02:41:12Z', 'destination' => ['id' => 'd1', 'name' => 'primary', 'region' => 'nl-ams'], 'git_sha' => '40f13e10683f', 'build_context' => true, 'pinned' => false, 'status' => 'successful'],
        'points' => [],
        'resources' => [
            ['kind' => 'serverless_database', 'name' => 'shop-db', 'from' => ['kind' => 'serverless_database', 'region' => 'fr-par'], 'to' => ['kind' => 'managed_database', 'region' => 'pl-waw', 'size' => 'db-dev-s'], 'action' => 'substitute', 'note' => 'serverless_sql_elsewhere', 'note_text' => 'Serverless SQL is only offered in Paris: a Managed PostgreSQL database (DB-DEV-S) takes its place.'],
            ['kind' => 'pull_zone', 'name' => 'shop-edge', 'from' => ['kind' => 'pull_zone', 'region' => 'fr-par'], 'to' => null, 'action' => 'keep', 'note' => 'edge_switch', 'note_text' => 'Stays; pointed at the new region only after your approval.'],
        ],
        'steps' => [
            ['key' => 'provision', 'label' => 'Set up the environment in the target region', 'approval' => false],
            ['key' => 'switch', 'label' => 'Point the domains and the CDN at the new region, after a separate approval', 'approval' => true],
        ],
        'cannot' => [['key' => 'no_variables', 'message' => 'The backups hold no variables (backup.secrets is off): you push them again yourself.']],
        'estimate' => ['monthly_cents' => 1743, 'currency' => 'EUR', 'lines' => [], 'estimate' => true, 'prices_checked_at' => '2026-10-06'],
        'data_bytes' => 15_500_000_000,
        ...$overrides,
    ];
}

test('dr:plan shows the point, where each resource lands, the steps and the estimate, and changes nothing', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DR_PLAN => Http::response(['data' => drPlan()]),
    ]);

    $this->artisan('dr:plan', ['environment' => 'production', '--region' => 'pl-waw'])
        ->expectsOutputToContain('Nothing is changed by this command.')
        ->expectsOutputToContain('run:59ee')
        ->expectsOutputToContain('does not need the Git provider')
        ->expectsOutputToContain('managed_database db-dev-s')
        ->expectsOutputToContain('about €17.43 a month')
        ->expectsOutputToContain('(asks you first)')
        ->expectsOutputToContain('you push them again yourself')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/disaster-recovery/plan') && $request['region'] === 'pl-waw');
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

test('dr:plan needs a region and fails when there is nothing to rebuild from or Brewless has it switched off', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DR_PLAN => Http::sequence()
            ->push(['data' => drPlan(['point' => null, 'cannot' => [['key' => 'no_point', 'message' => 'There is no recovery point to rebuild from yet.']]])])
            ->push(['message' => 'Disaster recovery is not switched on yet.', 'error' => 'disaster_recovery_disabled'], 404),
    ]);

    $this->artisan('dr:plan', ['environment' => 'production'])->expectsOutputToContain('--region')->assertFailed();
    $this->artisan('dr:plan', ['environment' => 'production', '--region' => 'nl-ams'])->expectsOutputToContain('no recovery point')->assertFailed();
    $this->artisan('dr:plan', ['environment' => 'production', '--region' => 'nl-ams'])->expectsOutputToContain('Disaster recovery is not switched on')->assertFailed();
});

/**
 * The rebuild's operation as Brewless answers it.
 *
 * @param  list<string>  $done
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function drOperation(string $status, array $done, array $overrides = []): array
{
    $steps = array_map(static fn (string $name): array => ['name' => $name, 'status' => in_array($name, $done, true) ? 'succeeded' : 'pending', 'error_message' => null], ['provision', 'backups', 'access', 'restore', 'source', 'deploy', 'finish']);

    return ['id' => 'op1', 'kind' => 'dr.rebuild', 'status' => $status, 'steps' => $steps, 'result' => null, 'error_message' => null, ...$overrides];
}

test('dr:run says what it makes and what stays, asks first, and follows the rebuild to its release', function (): void {
    Sleep::fake();
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DR_PLAN => Http::response(['data' => drPlan(['target_region' => 'nl-ams'])]),
        DR_RUN => Http::response(['data' => drOperation('running', ['provision'])], 201),
        DR_OPERATION => Http::sequence()
            ->push(['data' => drOperation('running', ['provision', 'backups', 'access'])])
            ->push(['data' => drOperation('succeeded', ['provision', 'backups', 'access', 'restore', 'source', 'deploy', 'finish'], ['result' => ['release' => 1, 'deploy_skipped' => null]])]),
    ]);

    $this->artisan('dr:run', ['environment' => 'production', '--region' => 'nl-ams'])
        ->expectsOutputToContain('as a new environment, production-nl-ams')
        ->expectsOutputToContain('about €17.43 a month')
        ->expectsOutputToContain('its domains and the CDN stay as they are')
        ->expectsConfirmation('Rebuild production in nl-ams?', 'yes')
        ->expectsOutputToContain('Environment set up in the target region')
        ->expectsOutputToContain('Databases and buckets put back')
        ->expectsOutputToContain('production-nl-ams runs release 1')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/disaster-recovery/run') && $request['region'] === 'nl-ams' && str_starts_with((string) $request['key'], 'cli-') && ! isset($request['point']));
});

test('dr:run starts nothing when the answer is no, or when there is nothing to rebuild from', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DR_PLAN => Http::sequence()
            ->push(['data' => drPlan()])
            ->push(['data' => drPlan(['cannot' => [['key' => 'point_in_lost_region', 'message' => 'Every recovery point is in Paris, the region you are leaving.']]])]),
        DR_RUN => Http::response(['data' => drOperation('queued', [])], 201),
    ]);

    $this->artisan('dr:run', ['environment' => 'production', '--region' => 'nl-ams'])->expectsConfirmation('Rebuild production in nl-ams?', 'no')->assertSuccessful();
    $this->artisan('dr:run', ['environment' => 'production', '--region' => 'nl-ams'])->expectsOutputToContain('the region you are leaving')->assertFailed();
    $this->artisan('dr:run', ['environment' => 'production'])->expectsOutputToContain('--region')->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

test('dr:run with a point and --no-wait starts it and leaves it running; a rebuild without source says to deploy', function (): void {
    Sleep::fake();
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DR_PLAN => Http::response(['data' => drPlan()]),
        DR_RUN => Http::sequence()
            ->push(['data' => drOperation('queued', [])], 201)
            ->push(['data' => drOperation('succeeded', ['provision', 'backups', 'access', 'restore', 'source', 'deploy', 'finish'], ['result' => ['release' => null, 'deploy_skipped' => 'no_source']])], 201),
    ]);

    $this->artisan('dr:run', ['environment' => 'production', '--region' => 'pl-waw', '--point' => '59ee', '--no-wait' => true, '--force' => true])
        ->expectsOutputToContain('The rebuild was started')
        ->assertSuccessful();
    $this->artisan('dr:run', ['environment' => 'production', '--region' => 'pl-waw', '--force' => true])
        ->expectsOutputToContain('Deploy the commit to production-pl-waw')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && ($request->data()['point'] ?? null) === '59ee');
});

test('dr:run says when the rebuild failed, in Brewless\'s words', function (): void {
    Sleep::fake();
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        DR_PLAN => Http::response(['data' => drPlan()]),
        DR_RUN => Http::response(['data' => drOperation('failed', ['provision', 'backups', 'access'], ['error_message' => 'Putting shop-db back failed: loading into the target failed'])], 201),
    ]);

    $this->artisan('dr:run', ['environment' => 'production', '--region' => 'nl-ams', '--force' => true])
        ->expectsOutputToContain('Putting shop-db back failed')
        ->assertFailed();
});

const DR_STATUS_NEW = 'https://acme.brewless.eu/cli/api/environments/env3/disaster-recovery';
const DR_SWITCH = 'https://acme.brewless.eu/cli/api/environments/env3/disaster-recovery/switch';
const DR_DEPLOY = 'https://acme.brewless.eu/cli/api/environments/env3/disaster-recovery/deploy';

/**
 * The application with its rebuild next to production.
 *
 * @return array<string, mixed>
 */
function drApplications(): array
{
    $applications = applications();
    $applications['data'][0]['environments'][] = ['id' => 'env3', 'slug' => 'production-nl-ams', 'name' => 'Production nl-ams'];

    return $applications;
}

/**
 * How the rebuild stands, as Brewless answers it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function drStatus(array $overrides = []): array
{
    return [
        'rebuild' => drOperation('succeeded', ['provision', 'backups', 'access', 'restore', 'source', 'deploy', 'finish']),
        'source' => ['id' => 'env1', 'slug' => 'production', 'name' => 'Production', 'region' => 'fr-par'],
        'rebuilt' => ['id' => 'env3', 'slug' => 'production-nl-ams', 'name' => 'Production nl-ams', 'region' => 'nl-ams'],
        'git_sha' => '40f13e10683f',
        'build_context' => true,
        'deploy_skipped' => null,
        'variables_missing' => [],
        'release' => ['number' => 1, 'status' => 'active'],
        'live' => true,
        'switch' => null,
        'switched' => false,
        'can_switch' => true,
        'edge' => true,
        'domains' => ['shop.example.eu'],
        'domains_left' => ['direct.shop.example.eu'],
        ...$overrides,
    ];
}

/**
 * The switch's operation as Brewless answers it.
 *
 * @param  list<string>  $done
 * @return array<string, mixed>
 */
function drSwitchOperation(string $status, array $done): array
{
    $steps = array_map(static fn (string $name): array => ['name' => $name, 'status' => in_array($name, $done, true) ? 'succeeded' : 'pending', 'error_message' => null, 'skipped' => $name === 'check'], ['check', 'hand', 'move', 'records', 'release', 'finish']);

    return ['id' => 'op2', 'kind' => 'dr.switch', 'status' => $status, 'steps' => $steps, 'result' => null, 'error_message' => null];
}

test('dr:status names the variables a rebuild still needs and what to run next, values never', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(drApplications()),
        DR_STATUS_NEW => Http::response(['data' => drStatus(['variables_missing' => ['APP_KEY', 'MAIL_PASSWORD'], 'release' => null, 'live' => false, 'can_switch' => false, 'deploy_skipped' => 'variables'])]),
    ]);

    $this->artisan('dr:status', ['environment' => 'production-nl-ams'])
        ->expectsOutputToContain('was rebuilt as production-nl-ams')
        ->expectsOutputToContain('APP_KEY, MAIL_PASSWORD')
        ->expectsOutputToContain('brewless dr:deploy production-nl-ams')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

test('dr:deploy starts the release of the recovery point', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(drApplications()),
        DR_DEPLOY => Http::response(['data' => ['id' => 'op3', 'kind' => 'release.deploy', 'status' => 'queued', 'steps' => [], 'result' => null]], 201),
    ]);

    $this->artisan('dr:deploy', ['environment' => 'production-nl-ams'])
        ->expectsOutputToContain('brewless releases production-nl-ams')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === DR_DEPLOY && str_starts_with((string) $request['key'], 'cli-'));
});

test('dr:switch says what moves and what stays, wants the name typed, and follows the switch', function (): void {
    Sleep::fake();
    Http::fake([
        '*/cli/api/applications' => Http::response(drApplications()),
        DR_STATUS_NEW => Http::response(['data' => drStatus()]),
        DR_SWITCH => Http::response(['data' => drSwitchOperation('running', ['check'])], 201),
        'https://acme.brewless.eu/cli/api/operations/op2' => Http::response(['data' => drSwitchOperation('succeeded', ['check', 'hand', 'move', 'records', 'release', 'finish'])]),
    ]);

    $this->artisan('dr:switch', ['environment' => 'production-nl-ams'])
        ->expectsOutputToContain('Domains that move: shop.example.eu')
        ->expectsOutputToContain('direct.shop.example.eu point at the container of production itself')
        ->expectsOutputToContain('Without --check')
        ->expectsQuestion('Type production-nl-ams to switch the domains to it', 'production-nl-ams')
        ->expectsOutputToContain('The edge with the domains points at the rebuild')
        ->expectsOutputToContain('The domains lead to production-nl-ams')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === DR_SWITCH && $request['confirm'] === 'production-nl-ams' && $request['check'] === false);
});

test('dr:switch switches nothing without the name, and refuses an environment that is no rebuild', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(drApplications()),
        DR_STATUS_NEW => Http::response(['data' => drStatus()]),
        'https://acme.brewless.eu/cli/api/environments/env1/disaster-recovery' => Http::response(['data' => drStatus()]),
    ]);

    $this->artisan('dr:switch', ['environment' => 'production-nl-ams', '--check' => true])
        ->expectsQuestion('Type production-nl-ams to switch the domains to it', 'production')
        ->expectsOutputToContain('Nothing was switched')
        ->assertSuccessful();
    $this->artisan('dr:switch', ['environment' => 'production'])
        ->expectsOutputToContain('is not a rebuild')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});
