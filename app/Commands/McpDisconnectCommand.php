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

final class McpDisconnectCommand extends Command
{
    use ConfiguresMcp;
    use TalksToBrewless;

    protected $signature = 'mcp:disconnect
        {--client=* : Only this AI client; repeat it for several}
        {--organisation=* : The organisation whose entry to remove; repeat it for several}
        {--name= : The name of the entry, for one organisation; brewless-<organisation> by default}
        {--yes : Remove without asking first}';

    protected $description = 'Remove the Brewless MCP server of an organisation from your AI clients';

    public function handle(Clients $clients): int
    {
        return $this->attempt(function () use ($clients): int {
            $chosen = $this->givenClients($clients);
            $keys = $chosen === [] ? null : array_map(static fn (ClientDefinition $client): string => $client->key, $chosen);
            ['entries' => $entries] = $clients->entries($keys);

            $organisations = $this->organisations($entries);

            if ($organisations === []) {
                $this->components->info('No AI client on this machine has Brewless MCP.');

                return self::SUCCESS;
            }

            $names = $this->entryNames($organisations);
            $this->ensureConfirmable();

            // The entry by its name; without --name also any other entry that points at the organisation.
            $byUrl = ! is_string($this->option('name')) || $this->option('name') === '';
            $matching = array_values(array_filter($entries, static fn (array $entry): bool => in_array($entry['name'], $names, true)
                || ($byUrl && in_array($entry['organisation'], $organisations, true))));

            $failed = false;
            $files = [];

            foreach ($matching as $entry) {
                $client = $clients->get($entry['client']);
                $command = $client->hasCli() ? $client->removeViaCli($entry['name']) : null;

                if ($command !== null) {
                    $this->line('  <fg=gray>$</> '.$this->escape($this->commandLine($command)));

                    if (! $this->approved('Remove '.$entry['name'].' from '.$client->label.'?')) {
                        continue;
                    }

                    if ($this->runClient($command)) {
                        $this->components->info('Removed '.$entry['name'].' from '.$client->label.'.');
                    } else {
                        $failed = true;
                    }

                    continue;
                }

                if ($client->format === 'json') {
                    $files[$entry['file']] ??= ['client' => $client, 'names' => []];
                    $files[$entry['file']]['names'][] = $entry['name'];

                    continue;
                }

                $this->components->warn('Remove the [mcp_servers.'.$entry['name'].'] table from '.Clients::display($entry['file']).' by hand.');
            }

            foreach ($files as $path => ['client' => $client, 'names' => $removed]) {
                try {
                    $file = new JsonConfigFile($path);
                    $after = $file;

                    foreach ($removed as $name) {
                        $after = $after->with($after->withoutEntry((string) $client->configKey, $name));
                    }

                    $this->writeConfig($file, $after->contents());
                } catch (RuntimeException $exception) {
                    $this->components->error($exception->getMessage());
                    $failed = true;
                }
            }

            foreach ($chosen as $client) {
                // A client whose settings cannot be read, such as Mistral Vibe, is asked by its own command.
                if ($client->format === null && $client->hasCli()) {
                    foreach ($names as $name) {
                        $command = $client->removeViaCli($name);

                        if ($command !== null && $this->approved('Remove '.$name.' from '.$client->label.'?')) {
                            $failed = ! $this->runClient($command) || $failed;
                        }
                    }
                }
            }

            if ($matching === [] && array_filter($chosen, static fn (ClientDefinition $client): bool => $client->format === null) === []) {
                $this->components->warn('No entry of '.implode(', ', $organisations).' was found in your AI clients.');
            }

            $this->newLine();

            foreach ($organisations as $organisation) {
                $this->line('  The connection to <options=bold>'.$organisation.'</> still exists in Brewless until you revoke it in its console: '.Endpoint::consoleUrl($organisation));
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        });
    }

    /**
     * The organisations given, or picked from those the clients have entries for.
     *
     * @param  list<array{client: string, label: string, name: string, url: string, scope: string, file: string, organisation: string|null}>  $entries
     * @return list<string>
     */
    private function organisations(array $entries): array
    {
        $given = $this->givenOrganisations();

        if ($given !== []) {
            return $given;
        }

        if (! $this->input->isInteractive()) {
            throw new RuntimeException('Pass --organisation=<slug> (repeat it for several organisations).');
        }

        $found = array_values(array_unique(array_filter(array_column($entries, 'organisation'), is_string(...))));
        sort($found);

        if ($found === []) {
            return [];
        }

        return array_values(array_map(strval(...), multiselect(
            label: 'Which organisations should be removed?',
            options: $found,
            required: true,
        )));
    }
}
