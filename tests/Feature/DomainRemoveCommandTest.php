<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function removeOperation(string $status, ?string $error = null, array $result = []): array
{
    return ['data' => ['id' => 'op1', 'status' => $status, 'error_message' => $error, 'steps' => [['name' => 'detach_domain', 'status' => $status === 'queued' ? 'pending' : $status]], 'result' => $result]];
}

beforeEach(function (): void {
    signedIn();
    project();
});

test('domain:remove asks first, follows the operation and passes on what to do with the DNS record', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/domains/remove' => Http::response(removeOperation('queued'), 201),
        '*/cli/api/operations/op1' => Http::response(removeOperation('succeeded', null, ['hostname' => 'docs.example.eu', 'notices' => ['The DNS record of docs.example.eu still points at this environment.']])),
    ]);

    $this->artisan('domain:remove', ['environment' => 'production', 'hostname' => 'Docs.Example.eu'])
        ->expectsConfirmation('Take docs.example.eu off production? Visitors of docs.example.eu then no longer reach it.', 'yes')
        ->expectsOutputToContain('docs.example.eu is no longer a domain of production.')
        ->expectsOutputToContain('The DNS record of docs.example.eu still points at this environment.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/environments/env1/domains/remove') && $request['hostname'] === 'docs.example.eu' && strlen($request['key']) >= 8);
});

test('a no removes nothing', function (): void {
    Http::fake(['*/cli/api/applications' => Http::response(applications())]);

    $this->artisan('domain:remove', ['environment' => 'production', 'hostname' => 'docs.example.eu'])
        ->expectsConfirmation('Take docs.example.eu off production? Visitors of docs.example.eu then no longer reach it.', 'no')
        ->expectsOutputToContain('Nothing was removed.')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/domains/remove'));
});

test('without a terminal it needs --force', function (): void {
    Http::fake(['*/cli/api/applications' => Http::response(applications())]);

    $this->artisan('domain:remove', ['environment' => 'production', 'hostname' => 'docs.example.eu', '--no-interaction' => true])
        ->expectsOutputToContain('Pass --force')
        ->assertFailed();
});

test('a refusal of Brewless is shown and fails', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        '*/environments/env1/domains/remove' => Http::response(['message' => 'cdn.example.eu is the files address of this environment.', 'errors' => ['hostname' => ['cdn.example.eu is the files address of this environment.']]], 422),
    ]);

    $this->artisan('domain:remove', ['environment' => 'production', 'hostname' => 'cdn.example.eu', '--force' => true])
        ->expectsOutputToContain('files address')
        ->assertFailed();
});
