<?php

declare(strict_types=1);

namespace App\Support\Mcp;

use Closure;
use RuntimeException;

/**
 * The AI clients Brewless MCP can be added to, and the Brewless entries they hold.
 */
final class Clients
{
    /**
     * The oldest version of a client's command line known to add a remote MCP
     * server and sign in to it with OAuth. Until MCP-34 publishes the versions
     * Brewless tested, mcp:doctor warns below these.
     */
    public const array MINIMUM_VERSIONS = [
        'claude' => '2.0.0',
        'codex' => '0.46.0',
        'vscode' => '1.102.0',
        'gemini' => '0.9.0',
    ];

    /** @var array<string, ClientDefinition>|null */
    private ?array $all = null;

    /**
     * @return array<string, ClientDefinition>
     */
    public function all(): array
    {
        return $this->all ??= array_column(self::definitions(), null, 'key');
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    public function get(string $key): ClientDefinition
    {
        return $this->all()[$key] ?? throw new RuntimeException('"'.$key.'" is not a client Brewless knows. Pass --client='.implode('|', $this->keys()).'.');
    }

    /**
     * The clients found on this machine.
     *
     * @return array<string, ClientDefinition>
     */
    public function detected(): array
    {
        return array_filter($this->all(), static fn (ClientDefinition $client): bool => $client->detect());
    }

    /**
     * The Brewless entries in the settings of the clients, and the settings
     * files that could not be read. An entry is Brewless's when its name
     * starts with brewless or its URL is on the Brewless domain.
     *
     * @param  list<string>|null  $keys  only these clients
     * @return array{entries: list<array{client: string, label: string, name: string, url: string, scope: string, file: string, organisation: string|null}>, problems: list<array{client: string, file: string, message: string}>}
     */
    public function entries(?array $keys = null): array
    {
        $entries = [];
        $problems = [];

        foreach ($this->all() as $client) {
            if ($keys !== null && ! in_array($client->key, $keys, true)) {
                continue;
            }

            foreach ($client->configPaths() as $scope => $path) {
                if (! is_file($path)) {
                    continue;
                }

                try {
                    $found = self::servers($client, $path);
                } catch (RuntimeException $exception) {
                    $problems[] = ['client' => $client->key, 'file' => $path, 'message' => $exception->getMessage()];

                    continue;
                }

                foreach ($found as $name => $url) {
                    if (! str_starts_with(strtolower($name), 'brewless') && ! Endpoint::isBrewless($url)) {
                        continue;
                    }

                    $entries[] = [
                        'client' => $client->key,
                        'label' => $client->label,
                        'name' => $name,
                        'url' => $url,
                        'scope' => $scope,
                        'file' => $path,
                        'organisation' => Endpoint::organisationOf($url),
                    ];
                }
            }
        }

        return ['entries' => $entries, 'problems' => $problems];
    }

    /**
     * The MCP servers in one settings file of a client, by name, with their URL.
     *
     * @return array<string, string>
     */
    public static function servers(ClientDefinition $client, string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        return $client->format === 'toml' ? self::tomlEntries($path) : self::jsonEntries($client, $path);
    }

    /**
     * A path as it can be shown or pasted: the home directory as ~.
     */
    public static function display(string $path): string
    {
        $home = ClientDefinition::home();

        return $home !== '' && str_starts_with($path, $home.'/') ? '~'.substr($path, strlen($home)) : $path;
    }

    /**
     * @return array<string, string> name => URL
     */
    private static function jsonEntries(ClientDefinition $client, string $path): array
    {
        $servers = (new JsonConfigFile($path))->entries((string) $client->configKey);
        $found = [];

        foreach ($servers as $name => $entry) {
            $url = is_array($entry) ? $client->urlOf($entry) : null;

            if ($url !== null) {
                $found[(string) $name] = $url;
            }
        }

        return $found;
    }

    /**
     * The [mcp_servers.<name>] tables of a TOML settings file such as Codex's,
     * read only as far as their url: Brewless writes no TOML.
     *
     * @return array<string, string> name => URL
     */
    private static function tomlEntries(string $path): array
    {
        $found = [];
        $current = null;

        foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
            $line = trim($line);

            if (str_starts_with($line, '[')) {
                $current = preg_match('/^\[mcp_servers\.(?:"([^"]+)"|([A-Za-z0-9_-]+))\]$/', $line, $match) === 1 ? ($match[1] !== '' ? $match[1] : $match[2]) : null;

                continue;
            }

            if ($current !== null && preg_match('/^url\s*=\s*["\']([^"\']*)["\']/', $line, $match) === 1) {
                $found[$current] = $match[1];
            }
        }

        return $found;
    }

    /**
     * @return list<ClientDefinition>
     */
    private static function definitions(): array
    {
        $signIn = static fn (string $how): Closure => static fn (string $name, string $url): string => str_replace(':name', $name, $how);
        $byHand = static fn (string $how): Closure => static fn (string $name, string $url): string => str_replace([':name', ':url'], [$name, $url], $how);

        return [
            new ClientDefinition(
                key: 'claude',
                label: 'Claude Code',
                binary: 'claude',
                format: 'json',
                userConfig: '.claude.json',
                projectConfig: '.mcp.json',
                configKey: 'mcpServers',
                urlField: 'url',
                entryFields: ['type' => 'http'],
                directories: ['.claude'],
                add: static fn (string $name, string $url, string $scope): array => ['claude', 'mcp', 'add', '--transport', 'http', '--scope', $scope, $name, $url],
                remove: static fn (string $name): array => ['claude', 'mcp', 'remove', $name],
                instructions: $signIn('Run /mcp in Claude Code and pick :name to sign in.'),
            ),
            new ClientDefinition(
                key: 'codex',
                label: 'Codex',
                binary: 'codex',
                format: 'toml',
                userConfig: '.codex/config.toml',
                projectConfig: null,
                configKey: 'mcp_servers',
                urlField: 'url',
                entryFields: [],
                directories: ['.codex'],
                add: static fn (string $name, string $url, string $scope): array => ['codex', 'mcp', 'add', $name, '--url', $url],
                remove: static fn (string $name): array => ['codex', 'mcp', 'remove', $name],
                instructions: $signIn('Run: codex mcp login :name'),
            ),
            new ClientDefinition(
                key: 'cursor',
                label: 'Cursor',
                binary: null,
                format: 'json',
                userConfig: '.cursor/mcp.json',
                projectConfig: '.cursor/mcp.json',
                configKey: 'mcpServers',
                urlField: 'url',
                entryFields: [],
                directories: ['.cursor'],
                add: null,
                remove: null,
                instructions: $signIn('Open Cursor Settings, MCP, and choose Connect next to :name.'),
            ),
            new ClientDefinition(
                key: 'vscode',
                label: 'VS Code',
                binary: 'code',
                format: 'json',
                userConfig: self::vscodeUserDirectory().'/mcp.json',
                projectConfig: '.vscode/mcp.json',
                configKey: 'servers',
                urlField: 'url',
                entryFields: ['type' => 'http'],
                directories: [self::vscodeUserDirectory()],
                // code --add-mcp only writes the settings of the user; a project's file is edited instead.
                add: static fn (string $name, string $url, string $scope): ?array => $scope === 'user'
                    ? ['code', '--add-mcp', (string) json_encode(['name' => $name, 'type' => 'http', 'url' => $url], JSON_UNESCAPED_SLASHES)]
                    : null,
                remove: null,
                instructions: $signIn('Run "MCP: List Servers" in VS Code and start :name; VS Code asks you to sign in.'),
            ),
            new ClientDefinition(
                key: 'gemini',
                label: 'Gemini CLI',
                binary: 'gemini',
                format: 'json',
                userConfig: '.gemini/settings.json',
                projectConfig: '.gemini/settings.json',
                configKey: 'mcpServers',
                urlField: 'httpUrl',
                entryFields: [],
                directories: ['.gemini'],
                add: static fn (string $name, string $url, string $scope): array => ['gemini', 'mcp', 'add', '--transport', 'http', '--scope', $scope, $name, $url],
                remove: static fn (string $name): array => ['gemini', 'mcp', 'remove', $name],
                instructions: $signIn('Run /mcp auth :name in Gemini CLI.'),
            ),
            new ClientDefinition(
                key: 'zed',
                label: 'Zed',
                binary: null,
                format: 'json',
                userConfig: '.config/zed/settings.json',
                projectConfig: '.zed/settings.json',
                configKey: 'context_servers',
                urlField: 'url',
                entryFields: [],
                directories: ['.config/zed'],
                add: null,
                remove: null,
                instructions: $signIn('Zed asks you to sign in the first time its agent uses :name.'),
            ),
            new ClientDefinition(
                key: 'windsurf',
                label: 'Windsurf',
                binary: null,
                format: 'json',
                userConfig: '.codeium/windsurf/mcp_config.json',
                projectConfig: null,
                configKey: 'mcpServers',
                urlField: 'serverUrl',
                entryFields: [],
                directories: ['.codeium/windsurf'],
                add: null,
                remove: null,
                instructions: $signIn('Refresh the MCP servers in Windsurf\'s settings and sign in to :name when asked.'),
            ),
            new ClientDefinition(
                key: 'vibe',
                label: 'Mistral Vibe',
                binary: 'vibe',
                format: null,
                userConfig: null,
                projectConfig: null,
                configKey: null,
                urlField: 'url',
                entryFields: [],
                directories: ['.vibe'],
                add: static fn (string $name, string $url, string $scope): array => ['vibe', 'mcp', 'add', $name, '--url', $url],
                remove: static fn (string $name): array => ['vibe', 'mcp', 'remove', $name],
                instructions: $byHand('Vibe asks you to sign in the first time it uses :name. Without the vibe command, add a server named :name with the URL :url in Vibe\'s settings.'),
            ),
            new ClientDefinition(
                key: 'claude-desktop',
                label: 'Claude Desktop and claude.ai',
                binary: null,
                format: null,
                userConfig: null,
                projectConfig: null,
                configKey: null,
                urlField: 'url',
                entryFields: [],
                directories: [],
                add: null,
                remove: null,
                instructions: $byHand('In Claude: Settings, Connectors, Add custom connector, with the name :name and the URL :url. Then choose Connect.'),
            ),
            new ClientDefinition(
                key: 'chatgpt',
                label: 'ChatGPT',
                binary: null,
                format: null,
                userConfig: null,
                projectConfig: null,
                configKey: null,
                urlField: 'url',
                entryFields: [],
                directories: [],
                add: null,
                remove: null,
                instructions: $byHand('In ChatGPT: Settings, Apps and Connectors, Create, with the name :name and the URL :url. Then sign in when ChatGPT asks.'),
            ),
            new ClientDefinition(
                key: 'le-chat',
                label: 'Le Chat',
                binary: null,
                format: null,
                userConfig: null,
                projectConfig: null,
                configKey: null,
                urlField: 'url',
                entryFields: [],
                directories: [],
                add: null,
                remove: null,
                instructions: $byHand('In Le Chat: Connectors, Add connector, Custom MCP connector, with the name :name and the URL :url. Then sign in when Le Chat asks.'),
            ),
        ];
    }

    /**
     * Where VS Code keeps the settings of the user, relative to the home directory.
     */
    private static function vscodeUserDirectory(): string
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => 'Library/Application Support/Code/User',
            'Windows' => 'AppData/Roaming/Code/User',
            default => '.config/Code/User',
        };
    }
}
