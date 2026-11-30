<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Replacing the origin token as Brewless reports it.
 *
 * @return array<string, mixed>
 */
function originTokenOperation(string $status = 'succeeded'): array
{
    return [
        'id' => 'op1',
        'status' => $status,
        'steps' => array_map(
            static fn (string $name): array => ['name' => $name, 'status' => $status === 'succeeded' ? 'succeeded' : 'pending'],
            ['mint', 'check', 'edge', 'retire'],
        ),
        'result' => $status === 'succeeded' ? ['revision' => 2, 'retired_keys' => 1] : [],
        'error_message' => $status === 'failed'
            ? 'The web container kept refusing the new origin token (status 403). The edge still sends the old one, which still works, so the site keeps answering. Try again later.'
            : null,
    ];
}

beforeEach(function (): void {
    Sleep::fake();
});

test('edge:rotate-origin-token says what it does, asks, and names every step it took', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/edge/origin-token' => Http::response(['data' => originTokenOperation()], 201),
    ]);

    $this->artisan('edge:rotate-origin-token', ['environment' => 'production'])
        ->expectsOutputToContain('No release is needed')
        ->expectsConfirmation('Replace the origin token of production?', 'yes')
        ->expectsOutputToContain('New token made in your Secret Manager')
        ->expectsOutputToContain('Your web container lets the new token in')
        ->expectsOutputToContain('The edge sends the new token')
        ->expectsOutputToContain('The token before it deleted')
        ->expectsOutputToContain('version 2 in your Secret Manager')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/environments/env1/edge/origin-token') && strlen($request['key']) >= 8);
});

test('saying no to a new origin token replaces nothing', function (): void {
    signedIn();
    project();

    Http::fake(['*/cli/api/applications' => Http::response(applications())]);

    $this->artisan('edge:rotate-origin-token', ['environment' => 'production'])
        ->expectsConfirmation('Replace the origin token of production?', 'no')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/edge/origin-token'));
});

test('a new origin token that is refused says why and fails', function (): void {
    signedIn();
    project();

    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/edge/origin-token' => Http::response(['data' => originTokenOperation('failed')], 201),
    ]);

    $this->artisan('edge:rotate-origin-token', ['environment' => 'production', '--force' => true])
        ->expectsOutputToContain('kept refusing the new origin token')
        ->assertFailed();
});
