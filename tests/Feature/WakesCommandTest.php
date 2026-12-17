<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;

test('wakes lists what reached the container, most first', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => [
            'hours' => 24,
            'origin_requests' => 1234,
            'storage_requests' => 12,
            'complete' => false,
            'paths' => [
                ['path' => '/?utm_source=…', 'requests' => 800, 'statuses' => ['MISS' => 790, 'EXPIRED' => 10]],
                ['path' => '/contact', 'requests' => 34, 'statuses' => ['-' => 34]],
            ],
            'unavailable' => null,
        ]]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('1,234 requests reached the web container of production in the last 24 hours.')
        ->expectsTable(['Address', 'Requests', 'Cache status'], [
            ['/?utm_source=…', '800', 'MISS 790, EXPIRED 10'],
            ['/contact', '34', 'no cache 34'],
        ])
        ->expectsOutputToContain('counted from the newest')
        ->expectsOutputToContain('12 requests for built files went to your storage zone instead')
        ->assertSuccessful();
});

test('a log that cannot be read says why', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => ['hours' => 24, 'origin_requests' => 0, 'storage_requests' => 0, 'complete' => true, 'paths' => [], 'unavailable' => 'logging_off']]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('Logging is off for this pull zone at bunny.net')
        ->assertFailed();
});

test('pages the edge took from the storage zone are named apart (BL-271)', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => [
            'hours' => 24,
            'origin_requests' => 615,
            'storage_requests' => 0,
            'page_requests' => 6186,
            'edge_requests' => 12,
            'mcp_requests' => 129,
            'pages_known' => false,
            'complete' => true,
            'paths' => [['path' => '/mcp', 'requests' => 48, 'statuses' => ['-' => 48]]],
            'unavailable' => null,
        ]]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('615 requests reached the web container of production')
        ->expectsOutputToContain('6,186 requests were pages the edge took from your storage zone (edge.keep_pages)')
        ->expectsOutputToContain('12 requests were answered by the edge itself')
        ->expectsOutputToContain('129 requests to your MCP server were answered by the edge itself (brewless:mcp)')
        ->expectsOutputToContain('more folders of pages than are read at once')
        ->assertSuccessful();
});

test('requests for a file with a version say the log cannot place them (BL-274)', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => [
            'hours' => 24,
            'origin_requests' => 2384,
            'storage_requests' => 3172,
            'versioned_requests' => 412,
            'complete' => true,
            'paths' => [['path' => '/mcp', 'requests' => 60, 'statuses' => ['-' => 60]]],
            'unavailable' => null,
        ]]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('412 of the requests above asked for a file with a version (?v=)')
        ->assertSuccessful();
});

/**
 * What Brewless 538 answers next to the addresses (BL-572, BL-573): the wake-ups of the web
 * container with a finer cause for one from outside the edge, the instances added beside a
 * running one, and every container with its wake-ups per day and over the last day.
 *
 * @return array<string, mixed>
 */
function wakersWithContainers(): array
{
    return [
        'hours' => 24,
        'origin_requests' => 40,
        'storage_requests' => 0,
        'complete' => true,
        'paths' => [['path' => '/mcp', 'requests' => 40, 'statuses' => ['-' => 40]]],
        'wakes' => [
            ['at' => '2026-12-12T13:00:20+00:00', 'path' => null, 'client' => null, 'host' => null, 'code' => null, 'quiet_seconds' => null, 'class' => null, 'cause' => 'outside_edge', 'cause_detail' => 'cron', 'cron' => 'schedule-run', 'evidence' => 'schedule'],
            ['at' => '2026-12-12T12:30:00+00:00', 'path' => null, 'client' => null, 'host' => null, 'code' => null, 'quiet_seconds' => null, 'class' => null, 'cause' => 'outside_edge', 'cause_detail' => 'instance_swap', 'cron' => null, 'evidence' => 'container_log'],
            ['at' => '2026-12-12T11:00:00+00:00', 'path' => '/mcp', 'client' => 'Claude-User', 'host' => 'example.eu', 'code' => 401, 'quiet_seconds' => 900, 'class' => 'unknown_bot', 'cause' => 'request', 'cause_detail' => null, 'cron' => null, 'evidence' => null],
        ],
        'wakes_measured' => true,
        'wake_count' => 3,
        'added_instances' => 2,
        'containers' => [
            ['name' => 'web', 'role' => 'web', 'days' => [['day' => '2026-12-11', 'wakes' => 5, 'awake_seconds' => 3000], ['day' => '2026-12-10', 'wakes' => 7, 'awake_seconds' => 4200]], 'last_24h' => ['wakes' => 3, 'awake_seconds' => 1800, 'causes' => null, 'starts' => null]],
            ['name' => 'worker', 'role' => 'worker', 'days' => [['day' => '2026-12-11', 'wakes' => 9, 'awake_seconds' => 5400]], 'last_24h' => ['wakes' => 3, 'awake_seconds' => 3720, 'causes' => ['cron:schedule' => 2, 'queue_trigger' => 1], 'starts' => [
                ['at' => '2026-12-12T12:17:00+00:00', 'cause_detail' => 'queue_trigger', 'cron' => null, 'evidence' => 'inferred'],
                ['at' => '2026-12-12T00:00:00+00:00', 'cause_detail' => 'cron', 'cron' => 'schedule', 'evidence' => 'schedule'],
            ]]],
            ['name' => 'gliner', 'role' => 'service', 'days' => [], 'last_24h' => ['wakes' => 1, 'awake_seconds' => 45, 'causes' => ['unknown' => 1], 'starts' => [['at' => '2026-12-12T09:00:00+00:00', 'cause_detail' => 'unknown', 'cron' => null, 'evidence' => null]]]],
        ],
        'containers_unavailable' => null,
        'unavailable' => null,
    ];
}

test('a wake-up from outside the edge says what it is put down to (BL-572)', function (): void {
    signedIn();
    project();
    config(['brewless.timezone' => 'UTC']);

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => wakersWithContainers()]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('The web container woke 3 times in the last 24 hours (by its own log).')
        ->expectsOutputToContain('cron schedule-run (by its schedule)')
        ->expectsOutputToContain('Scaleway replaced an instance (from the container\'s log)')
        ->expectsOutputToContain('/mcp · Claude-User · example.eu')
        ->expectsOutputToContain('2 times Scaleway started an instance beside one that was running; those are not wake-ups.')
        ->assertSuccessful();
});

test('every container says how often it woke, how long it was awake and what woke it (BL-573)', function (): void {
    signedIn();
    project();
    config(['brewless.timezone' => 'UTC']);

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => wakersWithContainers()]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('Every container, from Scaleway\'s own figures:')
        ->expectsTable(['Container', 'Woke (24 h)', 'Awake (24 h)', 'What woke it', 'Woke per day, newest first'], [
            ['web', '3', '30 min', 'see the wake-ups above', '5 7'],
            ['worker', '3', '1 h 2 min', 'cron schedule 2, its queue 1', '9'],
            ['gliner (service)', '1', '45 s', 'unknown 1', ''],
        ])
        ->expectsOutputToContain('Run with -v to list each start of a container')
        ->assertSuccessful();
});

test('with -v each start of a container is listed with its cause (BL-573)', function (): void {
    signedIn();
    project();
    config(['brewless.timezone' => 'UTC']);

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => wakersWithContainers()]),
    ]);

    $this->artisan('wakes', ['environment' => 'production', '-v' => true])
        ->expectsOutputToContain('Starts of worker, newest first:')
        ->expectsTable(['Started at', 'Cause'], [
            ['2026-12-12 12:17:00', 'its queue (inferred)'],
            ['2026-12-12 00:00:00', 'cron schedule (by its schedule)'],
        ])
        ->doesntExpectOutputToContain('Run with -v')
        ->assertSuccessful();
});

test('causes given as a list are read as well', function (): void {
    signedIn();
    project();
    $data = wakersWithContainers();
    $data['containers'] = [['name' => 'worker', 'role' => 'worker', 'days' => [], 'last_24h' => ['wakes' => 4, 'awake_seconds' => 120, 'causes' => [
        ['cause_detail' => 'cron', 'cron' => 'nightly', 'wakes' => 3],
        ['cause_detail' => 'release', 'cron' => null, 'wakes' => 1],
    ], 'starts' => []]]];

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => $data]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('cron nightly 3, a release 1')
        ->assertSuccessful();
});

test('figures per container that cannot be read say so, and the rest still shows', function (): void {
    signedIn();
    project();
    $data = wakersWithContainers();
    $data['containers'] = [];
    $data['containers_unavailable'] = 'no_metrics';

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => $data]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('40 requests reached the web container')
        ->expectsOutputToContain('Scaleway has no figures for the containers of this environment yet.')
        ->doesntExpectOutputToContain('Every container')
        ->assertSuccessful();
});

test('an older Brewless without containers or causes shows what it has', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => [
            'hours' => 24, 'origin_requests' => 5, 'storage_requests' => 0, 'complete' => true,
            'paths' => [['path' => '/', 'requests' => 5, 'statuses' => ['MISS' => 5]]],
            'wakes' => [['at' => '2026-12-12T11:00:00+00:00', 'path' => null, 'client' => null, 'host' => null, 'code' => null, 'quiet_seconds' => null, 'class' => null, 'cause' => 'outside_edge']],
            'wakes_measured' => true, 'wake_count' => 1, 'unavailable' => null,
        ]]),
    ]);

    $this->artisan('wakes', ['environment' => 'production'])
        ->expectsOutputToContain('The web container woke 1 time in the last 24 hours')
        ->expectsOutputToContain('not through the edge')
        ->doesntExpectOutputToContain('Every container')
        ->doesntExpectOutputToContain('beside one that was running')
        ->assertSuccessful();
});

test('--json prints everything Brewless answered', function (): void {
    signedIn();
    project();
    $data = wakersWithContainers();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/wakers' => Http::response(['data' => $data]),
    ]);

    $this->artisan('wakes', ['environment' => 'production', '--json' => true])
        ->expectsOutput((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
        ->assertSuccessful();
});
