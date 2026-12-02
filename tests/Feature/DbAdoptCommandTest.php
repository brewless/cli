<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    signedIn();
    project();
});

const ADOPT = 'https://acme.brewless.eu/cli/api/environments/env1/databases/adopt';

test('db:adopt takes an instance into the environment with every database, and says nothing was made in it', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        ADOPT => Http::response(['data' => ['id' => 'r1', 'name' => 'shop-db', 'kind' => 'database', 'region' => 'fr-par', 'all_databases' => true]], 201),
    ]);

    $this->artisan('db:adopt', ['environment' => 'production', 'instance' => '5e1f2a3b-1111-4222-8333-944455556666', '--database' => 'shop', '--all-databases' => true, '--exclude' => ['scratch']])
        ->expectsOutputToContain('Nothing was made in it')
        ->expectsOutputToContain('every database on it')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === ADOPT
        && $request['instance'] === '5e1f2a3b-1111-4222-8333-944455556666'
        && $request['database'] === 'shop'
        && $request['all_databases'] === true
        && $request['exclude_databases'] === ['scratch']);
});

test('db:adopt needs the main database', function (): void {
    $this->artisan('db:adopt', ['environment' => 'production', 'instance' => '5e1f2a3b-1111-4222-8333-944455556666'])->assertFailed();
});

test('db:adopt says why Brewless refused the instance', function (): void {
    Http::fake([
        '*/cli/api/applications' => Http::response(applications()),
        ADOPT => Http::response(['message' => 'The given data was invalid.', 'errors' => ['instance' => ['No such instance in this project.']]], 422),
    ]);

    $this->artisan('db:adopt', ['environment' => 'production', 'instance' => '00000000-0000-4000-8000-000000000000', '--database' => 'shop'])
        ->expectsOutputToContain('No such instance in this project.')
        ->assertFailed();
});
