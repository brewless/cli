<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Support\Credentials;
use App\Support\Mcp\ClientDefinition;
use App\Support\Mcp\Clients;
use App\Support\Mcp\ConfigDiff;
use App\Support\Mcp\Endpoint;
use App\Support\Mcp\JsonConfigFile;
use App\Support\Project;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\text;

/**
 * What the mcp:* commands share: which organisations and clients, and how a
 * change to a client is shown and confirmed before it is made.
 */
trait ConfiguresMcp
{
    /**
     * The organisations given with --organisation, checked.
     *
     * @return list<string>
     */
    protected function givenOrganisations(): array
    {
        $given = array_filter((array) $this->option('organisation'), static fn (mixed $value): bool => is_string($value) && trim($value) !== '');

        return array_values(array_unique(array_map(Endpoint::organisation(...), $given)));
    }

    /**
     * The organisations to add: given, or picked from those this machine is signed in to.
     *
     * @return list<string>
     */
    protected function chooseOrganisations(): array
    {
        $given = $this->givenOrganisations();

        if ($given !== []) {
            return $given;
        }

        if (! $this->input->isInteractive()) {
            throw new RuntimeException('Pass --organisation=<slug> (repeat it for several organisations).');
        }

        $signedIn = resolve(Credentials::class)->organisations((string) config('brewless.host'));
        $current = $this->projectOrganisation();

        if ($signedIn === []) {
            return [Endpoint::organisation(text(
                label: 'Which organisation?',
                placeholder: 'acme',
                default: $current ?? '',
                required: true,
                hint: 'Its slug, as in <organisation>.'.Endpoint::domain(),
            ))];
        }

        $options = array_values(array_unique([...$signedIn, ...($current === null ? [] : [$current])]));

        return array_values(array_map(Endpoint::organisation(...), multiselect(
            label: 'Which organisations?',
            options: $options,
            default: $current === null ? [] : [$current],
            required: true,
            hint: 'Each gets its own entry and its own sign-in.',
        )));
    }

    /**
     * The organisation of brewless.yml here, when there is one that can be read.
     */
    protected function projectOrganisation(): ?string
    {
        try {
            return Project::exists((string) getcwd()) ? Project::read((string) getcwd())->organisation : null;
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * The clients given with --client, checked.
     *
     * @return list<ClientDefinition>
     */
    protected function givenClients(Clients $clients): array
    {
        $given = array_filter((array) $this->option('client'), static fn (mixed $value): bool => is_string($value) && trim($value) !== '');

        return array_values(array_map(static fn (string $key): ClientDefinition => $clients->get(strtolower(trim($key))), array_unique($given)));
    }

    /**
     * The entry name: --name for one organisation, brewless-<organisation> otherwise.
     *
     * @param  list<string>  $organisations
     * @return array<string, string> organisation => entry name
     */
    protected function entryNames(array $organisations): array
    {
        $name = $this->option('name');

        if (is_string($name) && $name !== '') {
            if (count($organisations) !== 1) {
                throw new RuntimeException('--name is for one organisation; with several, each entry is named brewless-<organisation>.');
            }

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $name) !== 1) {
                throw new RuntimeException('--name may hold letters, digits, dashes and underscores.');
            }

            return [$organisations[0] => $name];
        }

        return array_combine($organisations, array_map(Endpoint::entryName(...), $organisations));
    }

    /**
     * Ask before a change, unless --yes said yes already.
     */
    protected function approved(string $question): bool
    {
        return $this->option('yes') === true || confirm(label: $question, default: true);
    }

    /**
     * Without a terminal, only --yes can confirm a change.
     */
    protected function ensureConfirmable(): void
    {
        if (! $this->input->isInteractive() && $this->option('yes') !== true) {
            throw new RuntimeException('Without a terminal to confirm in, pass --yes to change your AI clients (or --print to only see what to do).');
        }
    }

    /**
     * A command as it would be typed.
     *
     * @param  list<string>  $command
     */
    protected function commandLine(array $command): string
    {
        return implode(' ', array_map(static fn (string $part): string => preg_match('/^[A-Za-z0-9_.:\/=@+-]+$/', $part) === 1 ? $part : escapeshellarg($part), $command));
    }

    /**
     * Run a client's own command and say how it went.
     *
     * @param  list<string>  $command
     */
    protected function runClient(array $command): bool
    {
        $result = Process::timeout(60)->run($command);

        if ($result->failed()) {
            $output = trim($result->errorOutput() !== '' ? $result->errorOutput() : $result->output());
            $this->components->error($this->commandLine([$command[0], ...array_slice($command, 1, 2)]).' failed'.($output === '' ? '.' : ': '.$output));

            return false;
        }

        return true;
    }

    /**
     * Show the change to a settings file as a diff, ask, and write it.
     */
    protected function writeConfig(JsonConfigFile $file, string $after): bool
    {
        $before = $file->contents();

        if ($before === $after) {
            return true;
        }

        $this->newLine();

        foreach (ConfigDiff::unified($before, $after, Clients::display($file->path)) as $line) {
            $this->line('  '.match ($line[0] ?? ' ') {
                '+' => str_starts_with($line, '+++') ? '<options=bold>'.$this->escape($line).'</>' : '<fg=green>'.$this->escape($line).'</>',
                '-' => str_starts_with($line, '---') ? '<options=bold>'.$this->escape($line).'</>' : '<fg=red>'.$this->escape($line).'</>',
                '@' => '<fg=cyan>'.$this->escape($line).'</>',
                default => $this->escape($line),
            });
        }

        $this->newLine();

        if ($file->linksOutside([ClientDefinition::home(), (string) getcwd()]) && ! $this->approved(Clients::display($file->path).' is a link to '.$file->target().'. Write there?')) {
            return false;
        }

        if (! $this->approved('Write '.Clients::display($file->path).'?')) {
            $this->line('  Left '.Clients::display($file->path).' as it is.');

            return false;
        }

        $file->write($after);
        $this->components->info('Wrote '.Clients::display($file->path).'.');

        return true;
    }

    protected function escape(string $text): string
    {
        return OutputFormatter::escape($text);
    }
}
