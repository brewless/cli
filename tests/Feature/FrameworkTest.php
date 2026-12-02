<?php

declare(strict_types=1);

use App\Support\Framework;

/**
 * The Cargo.toml of a Laravel for Rust application, as `laravel new` for Rust leaves it.
 */
function cargo(string $dependencies): string
{
    return <<<TOML
        [package]
        name = "shop"
        version = "0.1.0"
        edition = "2024"

        [lib]
        name = "app"

        {$dependencies}

        [profile.dev]
        debug = "line-tables-only"
        TOML;
}

test('a Cargo.toml that depends on laravel-rust is Laravel for Rust', function (string $dependencies): void {
    file_put_contents($this->project.'/Cargo.toml', cargo($dependencies));

    expect(Framework::detect($this->project))->toBe('laravel-rust');
})->with([
    'a table with features' => ["[dependencies]\nserde = \"1\"\nlaravel-rust = { version = \"0.1\", features = [\"database-postgres\"] }"],
    'a version alone' => ["[dependencies]\nlaravel-rust=\"0.1\""],
    'a comment behind it' => ["[dependencies]\nlaravel-rust = \"0.1\" # the framework"],
    'a quoted key' => ["[dependencies]\n\"laravel-rust\" = \"0.1\""],
    'a table of its own' => ["[dependencies.laravel-rust]\nversion = \"0.1\""],
    'from the workspace' => ["[dependencies]\nlaravel-rust.workspace = true"],
    'under another name' => ["[dependencies]\nlaravel = { package = \"laravel-rust\", version = \"0.1\" }"],
    'windows line ends' => ["[dependencies]\r\nlaravel-rust = \"0.1\"\r\n"],
]);

test('a Cargo.toml that does not depend on laravel-rust is not', function (string $dependencies): void {
    file_put_contents($this->project.'/Cargo.toml', cargo($dependencies));

    expect(Framework::detect($this->project))->toBe('generic');
})->with([
    'a line that is commented out' => ["[dependencies]\n# laravel-rust = \"0.1\"\nserde = \"1\""],
    'a table that is commented out' => ["# [dependencies.laravel-rust]\n[dependencies]\nserde = \"1\""],
    'a crate whose name only starts with it' => ["[dependencies]\nlaravel-rust-macros = \"0.1\"\nlaravel-rust_extras = \"0.1\""],
    'a table of a crate whose name only starts with it' => ["[dependencies.laravel-rust-macros]\nversion = \"0.1\""],
    'only to develop or to build with' => ["[dev-dependencies]\nlaravel-rust = \"0.1\"\n\n[build-dependencies]\nlaravel-rust = \"0.1\""],
    'named in a text' => ["[dependencies]\nserde = \"1\"\n\n[package.metadata]\nnote = \"not laravel-rust = 1 # yet\""],
    'another Cargo project' => ["[dependencies]\ntokio = \"1\""],
]);

test('a project with both keeps laravel, and Cargo goes before symfony and generic', function (): void {
    file_put_contents($this->project.'/Cargo.toml', cargo("[dependencies]\nlaravel-rust = \"0.1\""));
    file_put_contents($this->project.'/composer.json', json_encode(['require' => ['laravel/framework' => '^13.0']]));

    expect(Framework::detect($this->project))->toBe('laravel');

    file_put_contents($this->project.'/composer.json', json_encode(['require' => ['symfony/framework-bundle' => '^8.0']]));

    expect(Framework::detect($this->project))->toBe('laravel-rust');

    file_put_contents($this->project.'/composer.json', json_encode(['require' => ['php' => '^8.4']]));

    expect(Framework::detect($this->project))->toBe('laravel-rust');
});

test('without a Cargo.toml the composer.json decides as before, and neither is generic', function (): void {
    expect(Framework::detect($this->project))->toBe('generic');

    file_put_contents($this->project.'/composer.json', json_encode(['require' => ['symfony/framework-bundle' => '^8.0']]));

    expect(Framework::detect($this->project))->toBe('symfony');

    file_put_contents($this->project.'/composer.json', json_encode(['require' => ['laravel/framework' => '^13.0']]));

    expect(Framework::detect($this->project))->toBe('laravel');
});

test('a go.mod that requires go.laravel.com is Laravel for Go, without a PHP version', function (string $goMod): void {
    file_put_contents($this->project.'/go.mod', $goMod);

    expect(Framework::detect($this->project))->toBe('laravel-go')
        ->and(Framework::source('laravel-go'))->toBe('go.mod')
        ->and(Framework::hasPhp('laravel-go'))->toBeFalse();
})->with([
    'in a require block, as laravel new leaves it' => ["module app\n\ngo 1.27\n\nrequire (\n\tgithub.com/brewless/laravel-go v0.1.0\n\tgo.laravel.com v0.1.0\n)\n"],
    'on a require line of its own' => ["module app\n\nrequire go.laravel.com v0.1.0 // the framework\n"],
    'quoted' => ["module app\n\nrequire (\n\t\"go.laravel.com\" v0.1.0\n)\n"],
    'windows line ends' => ["module app\r\nrequire go.laravel.com v0.1.0\r\n"],
]);

test('a go.mod that does not require go.laravel.com is not', function (string $goMod): void {
    file_put_contents($this->project.'/go.mod', $goMod);

    expect(Framework::detect($this->project))->toBe('generic');
})->with([
    'commented out' => ["module app\n\n// require go.laravel.com v0.1.0\nrequire github.com/x/y v1.0.0\n"],
    'a module whose path only starts with it' => ["module app\n\nrequire (\n\tgo.laravel.com/extra v0.1.0\n\tgo.laravel.community v1.0.0\n)\n"],
    'replaced, not required' => ["module app\n\nreplace go.laravel.com => ../framework\n"],
    'the module itself' => ["module go.laravel.com\n\ngo 1.27\n"],
]);
