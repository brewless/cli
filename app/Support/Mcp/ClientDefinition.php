<?php

declare(strict_types=1);

namespace App\Support\Mcp;

use Closure;
use Illuminate\Support\Facades\Process;

/**
 * One AI client: how to tell it is on this machine, how its own command line
 * adds and removes an MCP server, where it keeps its settings and what an
 * entry looks like there. An entry holds a name, a transport and a URL; never
 * a token or a header.
 */
final readonly class ClientDefinition
{
    /**
     * @param  string|null  $binary  its command line, when it has one that manages MCP servers
     * @param  'json'|'toml'|null  $format  how its settings file is written; null for a client set up in its own screens only
     * @param  string|null  $userConfig  its settings for every project, relative to the home directory
     * @param  string|null  $projectConfig  its settings in a project, relative to the project
     * @param  string|null  $configKey  the key in the settings that holds the MCP servers
     * @param  array<string, string>  $entryFields  fields every entry gets besides its URL, such as the transport
     * @param  list<string>  $directories  directories under the home directory that show it is installed
     * @param  (Closure(string, string, string): ?list<string>)|null  $add  the command that adds an entry (name, URL, scope); null where it cannot
     * @param  (Closure(string): list<string>)|null  $remove  the command that removes an entry by name
     * @param  Closure(string, string): string  $instructions  what the person does next (name, URL)
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $binary,
        public ?string $format,
        public ?string $userConfig,
        public ?string $projectConfig,
        public ?string $configKey,
        public string $urlField,
        public array $entryFields,
        public array $directories,
        public ?Closure $add,
        public ?Closure $remove,
        public Closure $instructions,
    ) {}

    public static function home(): string
    {
        return rtrim((string) config('brewless.user_home'), '/\\');
    }

    /**
     * Whether the client is on this machine: its command on the PATH, or its settings directory.
     */
    public function detect(): bool
    {
        if ($this->hasCli()) {
            return true;
        }

        foreach ($this->directories as $directory) {
            if (is_dir(self::home().'/'.$directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether its own command line is on the PATH.
     */
    public function hasCli(): bool
    {
        return $this->binary !== null && Process::run('command -v '.escapeshellarg($this->binary))->successful();
    }

    /**
     * The command that adds the entry, or null when its command line cannot do it for this scope.
     *
     * @return list<string>|null
     */
    public function installViaCli(string $url, string $name, string $scope): ?array
    {
        return $this->add instanceof Closure ? ($this->add)($name, $url, $scope) : null;
    }

    /**
     * @return list<string>|null
     */
    public function removeViaCli(string $name): ?array
    {
        return $this->remove instanceof Closure ? ($this->remove)($name) : null;
    }

    /**
     * The settings file for a scope; a client without settings for a project uses its own.
     */
    public function configPath(string $scope): ?string
    {
        if ($scope === 'project' && $this->projectConfig !== null) {
            return getcwd().'/'.$this->projectConfig;
        }

        return $this->userConfig === null ? null : self::home().'/'.$this->userConfig;
    }

    /**
     * Every settings file it may keep Brewless entries in, by scope.
     *
     * @return array<string, string>
     */
    public function configPaths(): array
    {
        return array_filter([
            'user' => $this->userConfig === null ? null : self::home().'/'.$this->userConfig,
            'project' => $this->projectConfig === null ? null : getcwd().'/'.$this->projectConfig,
        ]);
    }

    /**
     * The entry as its settings file holds it: a transport and a URL, nothing else.
     *
     * @return array<string, string>
     */
    public function entry(string $url, string $name): array
    {
        return [...$this->entryFields, $this->urlField => $url];
    }

    /**
     * The URL an entry in its settings points at.
     *
     * @param  array<string, mixed>  $entry
     */
    public function urlOf(array $entry): ?string
    {
        foreach ([$this->urlField, 'url', 'httpUrl', 'serverUrl'] as $field) {
            if (is_string($entry[$field] ?? null)) {
                return $entry[$field];
            }
        }

        return null;
    }

    /**
     * The entry written as a snippet to paste by hand.
     */
    public function snippet(string $url, string $name): string
    {
        if ($this->format === 'toml') {
            return '[mcp_servers.'.$name."]\nurl = \"".$url.'"';
        }

        return (string) json_encode([$this->configKey ?? 'mcpServers' => [$name => $this->entry($url, $name)]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * What the person does next to sign in.
     */
    public function instructions(string $url, string $name): string
    {
        return ($this->instructions)($name, $url);
    }
}
