<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ConfiguresMcp;
use App\Commands\Concerns\TalksToBrewless;
use App\Support\Mcp\ClientDefinition;
use App\Support\Mcp\Clients;
use App\Support\Mcp\Endpoint;
use App\Support\Mcp\JsonConfigFile;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

use function Laravel\Prompts\multiselect;

final class McpInstallCommand extends Command
{
    use ConfiguresMcp;
    use TalksToBrewless;

    protected $signature = 'mcp:install
        {--client=* : The AI client: claude, codex, cursor, vscode, gemini, zed, windsurf, vibe, claude-desktop, chatgpt or le-chat; repeat it for several}
        {--organisation=* : The organisation whose MCP server to add; repeat it for several}
        {--scope=user : user (every project) or project (a file in this project, which may be committed: it holds only the URL)}
        {--name= : The name of the entry, for one organisation; brewless-<organisation> by default}
        {--url= : Another address of the server, for one organisation, such as a local installation}
        {--print : Only print the commands and settings, and change nothing}
        {--yes : Make the changes without asking first}';

    protected $description = 'Add the Brewless MCP server of your organisations to your AI clients';

    public function handle(Clients $clients): int
    {
        return $this->attempt(function () use ($clients): int {
            $scope = (string) $this->option('scope');

            if (! in_array($scope, ['user', 'project'], true)) {
                throw new RuntimeException('--scope is user or project.');
            }

            $chosen = $this->clients($clients);
            $organisations = $this->chooseOrganisations();
            $names = $this->entryNames($organisations);
            $urls = $this->urls($organisations);

            if ($this->option('print') === true) {
                $this->printAll($chosen, $names, $urls, $scope);

                return self::SUCCESS;
            }

            $this->ensureConfirmable();
            $steps = $this->plan($chosen, $names, $urls, $scope);
            $this->showPlan($steps, $urls);

            $failed = false;

            foreach ($steps as $step) {
                $failed = ! $this->apply($step) || $failed;
            }

            $this->closing($chosen, $names, $urls);

            return $failed ? self::FAILURE : self::SUCCESS;
        });
    }

    /**
     * @return list<ClientDefinition>
     */
    private function clients(Clients $clients): array
    {
        $given = $this->givenClients($clients);

        if ($given !== []) {
            return $given;
        }

        if (! $this->input->isInteractive()) {
            throw new RuntimeException('Pass --client='.implode('|', $clients->keys()).' (repeat it for several clients).');
        }

        $labels = array_map(static fn (ClientDefinition $client): string => $client->label, $clients->all());

        $picked = multiselect(
            label: 'Which AI clients?',
            options: $labels,
            default: array_keys($clients->detected()),
            required: true,
            hint: 'The ones found on this machine are picked already.',
        );

        return array_values(array_map(static fn (int|string $key): ClientDefinition => $clients->get((string) $key), $picked));
    }

    /**
     * @param  list<string>  $organisations
     * @return array<string, string> organisation => URL
     */
    private function urls(array $organisations): array
    {
        $url = $this->option('url');

        if (is_string($url) && $url !== '') {
            if (count($organisations) !== 1) {
                throw new RuntimeException('--url is for one organisation.');
            }

            return [$organisations[0] => Endpoint::override($url)];
        }

        return array_combine($organisations, array_map(Endpoint::url(...), $organisations));
    }

    /**
     * What will be done per client: its own command, an edit of its settings file, or something to do by hand.
     *
     * @param  list<ClientDefinition>  $chosen
     * @param  array<string, string>  $names
     * @param  array<string, string>  $urls
     * @return list<array{client: ClientDefinition, kind: string, commands?: list<list<string>>, file?: JsonConfigFile, after?: string, notes: list<string>, error?: string}>
     */
    private function plan(array $chosen, array $names, array $urls, string $scope): array
    {
        $steps = [];

        foreach ($chosen as $client) {
            $path = $client->configPath($scope);
            $existing = $path === null ? [] : $this->existing($client, $path);
            $viaCli = $client->hasCli() && $client->installViaCli('', '', $scope) !== null;

            if ($viaCli) {
                $commands = [];
                $notes = [];

                foreach ($names as $organisation => $name) {
                    if (($existing[$name] ?? null) === $urls[$organisation]) {
                        $notes[] = $name.' is there already.';

                        continue;
                    }

                    if (isset($existing[$name]) && ($remove = $client->removeViaCli($name)) !== null) {
                        $notes[] = $name.' points at '.$existing[$name].' now; it is replaced.';
                        $commands[] = $remove;
                    }

                    $commands[] = (array) $client->installViaCli($urls[$organisation], $name, $scope);
                }

                $steps[] = ['client' => $client, 'kind' => 'cli', 'commands' => $commands, 'notes' => $notes];

                continue;
            }

            if ($client->format === 'json' && $path !== null) {
                $file = new JsonConfigFile($path);

                try {
                    $after = $file;

                    foreach ($names as $organisation => $name) {
                        $after = $after->with($after->withEntry((string) $client->configKey, $name, $client->entry($urls[$organisation], $name)));
                    }

                    $notes = [];

                    foreach ($names as $organisation => $name) {
                        if (isset($existing[$name]) && $existing[$name] !== $urls[$organisation]) {
                            $notes[] = $name.' points at '.$existing[$name].' now; it is replaced.';
                        }
                    }

                    $steps[] = ['client' => $client, 'kind' => 'file', 'file' => $file, 'after' => $after->contents(), 'notes' => $notes];
                } catch (RuntimeException $exception) {
                    $steps[] = ['client' => $client, 'kind' => 'error', 'notes' => [], 'error' => $exception->getMessage()];
                }

                continue;
            }

            $steps[] = ['client' => $client, 'kind' => 'print', 'notes' => []];
        }

        return $steps;
    }

    /**
     * @return array<string, string>
     */
    private function existing(ClientDefinition $client, string $path): array
    {
        try {
            return Clients::servers($client, $path);
        } catch (RuntimeException) {
            return [];
        }
    }

    /**
     * The whole plan, once, before the first change.
     *
     * @param  list<array{client: ClientDefinition, kind: string, commands?: list<list<string>>, file?: JsonConfigFile, after?: string, notes: list<string>, error?: string}>  $steps
     * @param  array<string, string>  $urls
     */
    private function showPlan(array $steps, array $urls): void
    {
        $this->newLine();
        $this->line('  Brewless MCP for <options=bold>'.implode(', ', array_keys($urls)).'</>:');

        foreach ($steps as $step) {
            $what = match ($step['kind']) {
                'cli' => ($step['commands'] ?? []) === [] ? 'nothing to do' : 'with its own command',
                'file' => isset($step['file']) && ($step['after'] ?? '') !== $step['file']->contents() ? 'changes '.Clients::display($step['file']->path) : 'nothing to do',
                'error' => 'cannot be changed',
                default => $step['client']->format === 'toml' ? 'to add by hand in '.Clients::display((string) $step['client']->configPath('user')) : 'to add by hand',
            };

            $this->components->twoColumnDetail($step['client']->label, $what);
        }

        $this->newLine();
    }

    /**
     * @param  array{client: ClientDefinition, kind: string, commands?: list<list<string>>, file?: JsonConfigFile, after?: string, notes: list<string>, error?: string}  $step
     */
    private function apply(array $step): bool
    {
        $client = $step['client'];

        foreach ($step['notes'] as $note) {
            $this->line('  '.$client->label.': '.$note);
        }

        if ($step['kind'] === 'error') {
            $this->components->error($client->label.': '.($step['error'] ?? ''));

            return false;
        }

        if ($step['kind'] === 'file' && isset($step['file'], $step['after'])) {
            $this->writeConfig($step['file'], $step['after']);

            return true;
        }

        if ($step['kind'] !== 'cli' || ($step['commands'] ?? []) === []) {
            return true;
        }

        foreach ($step['commands'] as $command) {
            $this->line('  <fg=gray>$</> '.$this->escape($this->commandLine($command)));
        }

        if (! $this->approved('Run '.(count($step['commands']) === 1 ? 'this' : 'these').' for '.$client->label.'?')) {
            $this->line('  Left '.$client->label.' as it is.');

            return true;
        }

        foreach ($step['commands'] as $command) {
            if (! $this->runClient($command)) {
                return false;
            }
        }

        $this->components->info('Added to '.$client->label.'.');

        return true;
    }

    /**
     * --print: the command, settings or steps for every client and organisation.
     *
     * @param  list<ClientDefinition>  $chosen
     * @param  array<string, string>  $names
     * @param  array<string, string>  $urls
     */
    private function printAll(array $chosen, array $names, array $urls, string $scope): void
    {
        foreach ($chosen as $client) {
            $this->newLine();
            $this->line('  <options=bold>'.$client->label.'</>');

            foreach ($names as $organisation => $name) {
                $command = $client->installViaCli($urls[$organisation], $name, $scope);
                $path = $client->configPath($scope);

                if ($command !== null) {
                    $this->line('  '.$this->escape($this->commandLine($command)));
                }

                if ($client->format !== null && $path !== null) {
                    $this->line('  '.($command === null ? 'In' : 'Or in').' '.Clients::display($path).':');

                    foreach (explode("\n", $client->snippet($urls[$organisation], $name)) as $line) {
                        $this->line('    '.$this->escape($line));
                    }
                }

                if ($command === null && ($client->format === null || $path === null)) {
                    $this->line('  '.$this->escape($client->instructions($urls[$organisation], $name)));
                }
            }
        }

        $this->newLine();
        $this->line('  Nothing was changed.');
    }

    /**
     * Per organisation what was added, and what the person does next in each client.
     *
     * @param  list<ClientDefinition>  $chosen
     * @param  array<string, string>  $names
     * @param  array<string, string>  $urls
     */
    private function closing(array $chosen, array $names, array $urls): void
    {
        $this->newLine();

        foreach ($names as $organisation => $name) {
            $this->line('  <options=bold>'.$organisation.'</>: '.$name.' → '.$urls[$organisation]);

            foreach ($chosen as $client) {
                $this->line('    '.$client->label.': '.$this->escape($client->format === 'toml' && ! $client->hasCli()
                    ? 'add this to '.Clients::display((string) $client->configPath('user')).', then run codex mcp login '.$name.":\n      ".str_replace("\n", "\n      ", $client->snippet($urls[$organisation], $name))
                    : $client->instructions($urls[$organisation], $name)));
            }
        }

        $this->newLine();
        $this->line('  Your AI client signs in to each Brewless organisation itself (a browser window opens per organisation). New connections are read-only until you allow more in Brewless.');
    }
}
