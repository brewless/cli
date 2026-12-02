<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tells which framework a project uses from its Composer metadata, from
 * its Cargo.toml for Laravel for Rust, or from its go.mod for Laravel for Go. A guess a person can overrule:
 * `brewless init --framework=`.
 */
final class Framework
{
    /** Laravel for Rust: a Cargo project built to one binary, with no PHP version. */
    public const string LARAVEL_RUST = 'laravel-rust';

    /** Laravel for Go: a Go module built to one binary, with no PHP version. A trial (BL-E22). */
    public const string LARAVEL_GO = 'laravel-go';

    public const array KNOWN = ['laravel', self::LARAVEL_RUST, self::LARAVEL_GO, 'symfony', 'generic'];

    public static function detect(string $directory): string
    {
        $composer = json_decode((string) @file_get_contents($directory.'/composer.json'), true);
        $require = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require'] : [];

        return match (true) {
            isset($require['laravel/framework']) => 'laravel',
            self::cargoNamesLaravelRust($directory) => self::LARAVEL_RUST,
            self::goModRequiresLaravel($directory) => self::LARAVEL_GO,
            isset($require['symfony/framework-bundle']) => 'symfony',
            default => 'generic',
        };
    }

    /**
     * The file a detected framework was read from, for the line that says so.
     */
    public static function source(string $framework): string
    {
        return match ($framework) {
            self::LARAVEL_RUST => 'Cargo.toml',
            self::LARAVEL_GO => 'go.mod',
            default => 'composer.json',
        };
    }

    /**
     * Whether a framework is built with PHP. Laravel for Rust and Laravel
     * for Go are not: their brewless.yml names no PHP version and a deploy
     * asks for none.
     */
    public static function hasPhp(string $framework): bool
    {
        return $framework !== self::LARAVEL_RUST && $framework !== self::LARAVEL_GO;
    }

    /**
     * Whether the go.mod of the project requires `go.laravel.com`: on a
     * `require` line of its own, or as a line of a `require ( … )` block.
     * Read line by line: a comment is left out, and a module whose path
     * only starts with it (`go.laravel.com/x`) is not it.
     */
    private static function goModRequiresLaravel(string $directory): bool
    {
        $goMod = @file_get_contents($directory.'/go.mod');

        if (! is_string($goMod)) {
            return false;
        }

        $inBlock = false;

        foreach (preg_split('/\R/', $goMod) ?: [] as $line) {
            $comment = strpos($line, '//');
            $words = preg_split('/\s+/', trim($comment === false ? $line : substr($line, 0, $comment))) ?: [];
            $first = trim($words[0] ?? '', '"`');

            if ($inBlock) {
                if ($first === ')') {
                    $inBlock = false;
                } elseif ($first === 'go.laravel.com') {
                    return true;
                }

                continue;
            }

            if ($first !== 'require') {
                continue;
            }

            if (($words[1] ?? '') === '(') {
                $inBlock = true;
            } elseif (trim($words[1] ?? '', '"`') === 'go.laravel.com') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the Cargo.toml of the project depends on the crate
     * `laravel-rust`: a key of `[dependencies]`, a table
     * `[dependencies.laravel-rust]`, or another name with
     * `package = "laravel-rust"`. Read line by line, which is all of TOML
     * this needs: comments are left out, and a crate whose name only starts
     * with it, such as `laravel-rust-macros`, is not it.
     */
    private static function cargoNamesLaravelRust(string $directory): bool
    {
        $cargo = @file_get_contents($directory.'/Cargo.toml');

        if (! is_string($cargo)) {
            return false;
        }

        $name = '(?:laravel-rust|"laravel-rust"|\'laravel-rust\')';
        $renamed = '/(?:\A|[\s{,])package\s*=\s*["\']laravel-rust["\']/';
        $table = '';

        foreach (preg_split('/\R/', $cargo) ?: [] as $line) {
            $line = trim(self::withoutComment($line));

            if (preg_match('/\A\[\s*([^\[\]]+?)\s*\]\z/', $line, $header) === 1) {
                $table = (string) preg_replace('/\s*\.\s*/', '.', $header[1]);

                if (preg_match('/\Adependencies\.'.$name.'\z/', $table) === 1) {
                    return true;
                }

                continue;
            }

            if ($table === 'dependencies' && (preg_match('/\A'.$name.'\s*[=.]/', $line) === 1 || preg_match($renamed, $line) === 1)) {
                return true;
            }

            if (str_starts_with($table, 'dependencies.') && preg_match('/\Apackage\s*=\s*["\']laravel-rust["\']/', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * A line of TOML without its comment: a `#` inside a quoted string stays.
     */
    private static function withoutComment(string $line): string
    {
        $quote = null;

        for ($at = 0, $length = strlen($line); $at < $length; $at++) {
            $character = $line[$at];

            if ($quote !== null) {
                // A backslash escapes the next character in a "basic" string only.
                if ($character === '\\' && $quote === '"') {
                    $at++;
                } elseif ($character === $quote) {
                    $quote = null;
                }
            } elseif ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '#') {
                return substr($line, 0, $at);
            }
        }

        return $line;
    }
}
