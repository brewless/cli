<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

test('--follow waits for the release of a pushed commit and follows it until it is live', function (): void {
    signedIn();
    project();
    $commit = str_repeat('b', 40);

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/releases' => Http::sequence()
            ->push(['data' => [release(['id' => 'r1', 'number' => 1, 'status' => 'active'])]])
            ->push(['data' => [release(['id' => 'r2', 'number' => 2, 'status' => 'building', 'commit' => $commit]), release(['id' => 'r1', 'number' => 1, 'status' => 'active'])]]),
        '*/releases/r2' => Http::response(['data' => release(['id' => 'r2', 'number' => 2, 'status' => 'active', 'commit' => $commit, 'operation' => ['steps' => [
            ['name' => 'activate', 'status' => 'succeeded'],
        ]]])]),
        '*/addresses' => Http::response(['data' => [['url' => 'https://shop.example']]]),
    ]);

    $this->artisan('releases', ['environment' => 'production', '--follow' => $commit])
        ->expectsOutputToContain('Waiting for the release of commit bbbbbbbbbbbb on production.')
        ->expectsOutputToContain('Release 2 (building)')
        ->expectsOutputToContain('Release 2 is live.')
        ->assertSuccessful();
});

test('--follow fails when the release of the commit does not go live', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/releases' => Http::response(['data' => [release(['status' => 'migrating'])]]),
        '*/releases/r2' => Http::response(['data' => release(['status' => 'failed', 'operation' => ['error_message' => 'The release commands failed.', 'steps' => []]])]),
    ]);

    $this->artisan('releases', ['environment' => 'production', '--follow' => 'aaaaaaa'])
        ->expectsOutputToContain('Release 2 did not go live: The release commands failed.')
        ->assertFailed();
});

test('--follow counts a release that went live and was replaced since as live', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/releases' => Http::response(['data' => [release(['status' => 'superseded'])]]),
    ]);

    $this->artisan('releases', ['environment' => 'production', '--follow' => str_repeat('a', 40)])
        ->expectsOutputToContain('Release 2 went live, and a newer release has replaced it since.')
        ->assertSuccessful();
});

test('--follow gives up when no release of the commit appears in time, counted by the clock', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Carbon::setTestNow('2026-12-11 11:00:00');
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/releases' => Http::response(['data' => [release(['status' => 'active'])]]),
    ]);

    $this->artisan('releases', ['environment' => 'production', '--follow' => str_repeat('c', 40), '--wait' => 10])
        ->expectsOutputToContain('No release of commit cccccccccccc appeared on production within 10 seconds.')
        ->assertFailed();

    // The applications, then a look at 0, 5 and 10 seconds.
    Http::assertSentCount(4);
    expect(Carbon::now()->toTimeString())->toBe('11:00:10');
});

test('--follow refuses what is not a commit hash', function (): void {
    signedIn();
    project();

    Http::fake(['*/cli/api/applications' => Http::response(applications())]);

    $this->artisan('releases', ['environment' => 'production', '--follow' => 'main'])
        ->expectsOutputToContain('--follow takes a commit hash')
        ->assertFailed();
});
