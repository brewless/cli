<?php

declare(strict_types=1);

namespace App\Support\Mcp;

use RuntimeException;
use stdClass;

/**
 * A client's JSON settings file, changed only where Brewless's own entry is.
 * The rest keeps its order and the file's indentation; the file is replaced
 * in one step, keeps its mode, and starts readable by its owner only.
 */
final readonly class JsonConfigFile
{
    /**
     * @param  string|null  $contents  what the file is about to hold, to make several changes before one write
     */
    public function __construct(public string $path, private ?string $contents = null) {}

    public function exists(): bool
    {
        return $this->contents !== null || is_file($this->path);
    }

    /**
     * What the file holds; empty when there is none.
     */
    public function contents(): string
    {
        return $this->contents ?? (is_file($this->path) ? (string) file_get_contents($this->path) : '');
    }

    /**
     * The same file holding other contents, not yet written.
     */
    public function with(string $contents): self
    {
        return new self($this->path, $contents);
    }

    /**
     * The MCP servers under a key, such as mcpServers.
     *
     * @return array<string, mixed>
     */
    public function entries(string $key): array
    {
        $servers = json_decode((string) json_encode($this->decode()->{$key} ?? new stdClass), true);

        return is_array($servers) ? $servers : [];
    }

    /**
     * The file's contents with the entry added, or replaced when one of that name is there.
     *
     * @param  array<string, string>  $entry
     */
    public function withEntry(string $key, string $name, array $entry): string
    {
        $data = $this->decode();

        if (! isset($data->{$key}) || ! $data->{$key} instanceof stdClass) {
            $data->{$key} = new stdClass;
        }

        $data->{$key}->{$name} = (object) $entry;

        return $this->encode($data);
    }

    /**
     * The file's contents without the entry.
     */
    public function withoutEntry(string $key, string $name): string
    {
        $data = $this->decode();

        if (isset($data->{$key}) && $data->{$key} instanceof stdClass) {
            unset($data->{$key}->{$name});
        }

        return $this->encode($data);
    }

    /**
     * Where the file really is when it is a link, so a write replaces the file and not the link.
     */
    public function target(): string
    {
        if (! is_link($this->path)) {
            return $this->path;
        }

        $target = realpath($this->path);

        return $target === false ? $this->path : $target;
    }

    /**
     * Whether the file is a link to somewhere outside the given directories.
     *
     * @param  list<string>  $directories
     */
    public function linksOutside(array $directories): bool
    {
        if (! is_link($this->path)) {
            return false;
        }

        $target = $this->target();

        foreach ($directories as $directory) {
            $directory = realpath($directory);

            if ($directory !== false && str_starts_with($target, rtrim($directory, '/').'/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Replace the file in one step: written next to it first, then renamed over it.
     */
    public function write(string $contents): void
    {
        $target = $this->target();
        $directory = dirname($target);

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create '.$directory.'.');
        }

        $mode = is_file($target) ? fileperms($target) & 0777 : 0600;
        $temporary = $directory.'/.'.basename($target).'.brewless-'.bin2hex(random_bytes(4));

        // Created with the mode first, so the contents are never in a file others can read.
        touch($temporary);
        chmod($temporary, $mode);

        if (file_put_contents($temporary, $contents) === false || ! rename($temporary, $target)) {
            @unlink($temporary);

            throw new RuntimeException('Could not write '.$target.'.');
        }
    }

    private function decode(): stdClass
    {
        $contents = $this->contents();

        if (trim($contents) === '') {
            return new stdClass;
        }

        $data = json_decode($contents, false);

        if (! $data instanceof stdClass) {
            throw new RuntimeException(Clients::display($this->path).' is not valid JSON, so it was left as it is'.(str_contains($contents, '//') ? ' (it seems to hold comments)' : '').'. Fix it or add the entry by hand; mcp:install --print shows it.');
        }

        return $data;
    }

    private function encode(stdClass $data): string
    {
        $json = (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $indent = $this->indentation();

        if ($indent !== '    ') {
            $json = (string) preg_replace_callback('/^(?: {4})+/m', static fn (array $match): string => str_repeat($indent, intdiv(strlen($match[0]), 4)), $json);
        }

        return $json.(str_ends_with($this->contents(), "\n") || ! $this->exists() ? "\n" : '');
    }

    /**
     * The indentation the file uses: two spaces, four, or a tab. A new file gets two.
     */
    private function indentation(): string
    {
        if (preg_match('/^([ \t]+)\S/m', $this->contents(), $match) !== 1) {
            return '  ';
        }

        return str_starts_with($match[1], "\t") ? "\t" : (strlen($match[1]) >= 4 ? '    ' : '  ');
    }
}
