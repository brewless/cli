<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ConfiguresMcp;
use App\Commands\Concerns\TalksToBrewless;
use App\Support\Mcp\Clients;
use App\Support\Mcp\Endpoint;
use App\Support\Mcp\Probe;
use LaravelZero\Framework\Commands\Command;

final class McpStatusCommand extends Command
{
    use ConfiguresMcp;
    use TalksToBrewless;

    protected $signature = 'mcp:status
        {--organisation=* : Only these organisations; repeat it for several}
        {--json : Print the status as JSON}';

    protected $description = 'Show, per organisation, which AI clients have Brewless MCP and whether its server answers';

    public function handle(Clients $clients, Probe $probe): int
    {
        return $this->attempt(function () use ($clients, $probe): int {
            $given = $this->givenOrganisations();
            ['entries' => $entries, 'problems' => $problems] = $clients->entries();

            $organisations = $given !== [] ? $given : array_values(array_unique(array_filter(array_column($entries, 'organisation'), is_string(...))));
            sort($organisations);

            $status = [];

            foreach ($organisations as $organisation) {
                $status[$organisation] = $this->status($organisation, $entries, $probe);
            }

            $other = $given !== [] ? [] : array_values(array_filter($entries, static fn (array $entry): bool => $entry['organisation'] === null));

            if ($this->option('json') === true) {
                $this->line((string) json_encode([
                    'host' => Endpoint::domain(),
                    'organisations' => (object) $status,
                    'other_entries' => array_map($this->entry(...), $other),
                    'unreadable' => array_map(static fn (array $problem): array => ['client' => $problem['client'], 'file' => Clients::display($problem['file'])], $problems),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            if ($status === [] && $other === []) {
                $this->components->info('No AI client on this machine has Brewless MCP. Run: brewless mcp:install');
            }

            foreach ($status as $organisation => $state) {
                $this->show($organisation, $state);
            }

            foreach ($other as $entry) {
                $this->components->warn($entry['label'].' has '.$entry['name'].' pointing at '.$entry['url'].', which is not an organisation\'s server. Run: brewless mcp:doctor');
            }

            foreach ($problems as $problem) {
                $this->components->warn(Clients::display($problem['file']).' could not be read: it is not valid JSON.');
            }

            return self::SUCCESS;
        });
    }

    /**
     * @param  list<array{client: string, label: string, name: string, url: string, scope: string, file: string, organisation: string|null}>  $entries
     * @return array<string, mixed>
     */
    private function status(string $organisation, array $entries, Probe $probe): array
    {
        $result = $probe->organisation($organisation);

        return [
            'endpoint' => Endpoint::url($organisation),
            'console' => Endpoint::consoleUrl($organisation),
            'entries' => array_values(array_map($this->entry(...), array_filter($entries, static fn (array $entry): bool => $entry['organisation'] === $organisation))),
            'reachable' => $result['reachable'],
            'error' => $result['error'],
            'mcp' => match (true) {
                $result['switched_off'] !== null => 'switched_off',
                $result['challenge']['ok'] || $result['protocol_versions'] !== null => 'on',
                default => 'unknown',
            },
            'message' => $result['switched_off'],
            'metadata' => $result['metadata']['ok'],
            'challenge' => $result['challenge']['ok'],
            'protocol_versions' => $result['protocol_versions'],
        ];
    }

    /**
     * An entry as it is shown: the home directory as ~.
     *
     * @param  array{client: string, label: string, name: string, url: string, scope: string, file: string, organisation: string|null}  $entry
     * @return array{client: string, name: string, url: string, scope: string, file: string}
     */
    private function entry(array $entry): array
    {
        return ['client' => $entry['client'], 'name' => $entry['name'], 'url' => $entry['url'], 'scope' => $entry['scope'], 'file' => Clients::display($entry['file'])];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function show(string $organisation, array $state): void
    {
        $this->newLine();
        $this->line('  <options=bold>'.$organisation.'</> '.$state['endpoint']);

        $entries = (array) $state['entries'];
        $this->components->twoColumnDetail('Configured in', $entries === []
            ? '<fg=yellow>no client</>'
            : implode(', ', array_map(static fn (array $entry): string => $entry['client'].' ('.$entry['scope'].', '.$entry['name'].')', $entries)));

        $this->components->twoColumnDetail('Server', $state['reachable'] === true ? '<fg=green>answers</>' : '<fg=red>'.($state['error'] ?? 'does not answer').'</>');

        if ($state['reachable'] === true) {
            $this->components->twoColumnDetail('Brewless MCP', match ($state['mcp']) {
                'on' => '<fg=green>on</>',
                'switched_off' => '<fg=yellow>switched off</>: '.$this->escape((string) $state['message']),
                default => '<fg=yellow>no clear answer</>',
            });
            $this->components->twoColumnDetail('Sign-in metadata', $state['metadata'] === true ? '<fg=green>ok</>' : '<fg=red>not as expected</> (brewless mcp:doctor says more)');
            $this->components->twoColumnDetail('Sign-in challenge', $state['challenge'] === true ? '<fg=green>ok</>' : ($state['mcp'] === 'switched_off' ? 'none while switched off' : '<fg=red>not as expected</>'));
        }

        if (is_array($state['protocol_versions'])) {
            $this->components->twoColumnDetail('Protocol revisions', implode(', ', $state['protocol_versions']));
        }

        $this->components->twoColumnDetail('Your connections', (string) $state['console']);
    }
}
