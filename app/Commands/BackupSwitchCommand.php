<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\Backups;
use LaravelZero\Framework\Commands\Command;

final class BackupSwitchCommand extends Command
{
    use ManagesBackups;

    /** Which layer decided whether an environment backs up. */
    private const array SOURCES = [
        'default' => 'off by default',
        'organisation' => 'off for the organisation',
        'application' => 'from the application',
        'environment' => 'its own choice',
    ];

    protected $signature = 'backup:switch {state? : on or off; leave it out to only show the switch}';

    protected $description = 'Switch backups on or off for the application: on backs up its production environments only';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $state = $this->argument('state');

            if ($state !== null && ! in_array($state, ['on', 'off'], true)) {
                $this->components->error('Say on or off, or nothing to see how the switch stands.');

                return self::FAILURE;
            }

            $project = $this->project();
            $api = $this->api($project->organisation);
            $application = (string) $this->application($api, $project)['id'];
            $backups = new Backups($api);

            if ($state === null) {
                $this->show($backups->application($application));

                return self::SUCCESS;
            }

            // Switching off may ask for the mailed code first, when it stops backups that run (BL-398).
            $answer = $this->confirmingItIsYou($backups, fn (): array => $backups->switchApplication($application, $state === 'on'));

            $this->components->info($state === 'on'
                ? 'Backups are on for the production environments of '.$project->application.'. A test environment is switched on on its own Backups tab.'
                : 'Backups are off for '.$project->application.'. Environments switched on themselves keep backing up; nothing already backed up is deleted.');
            $this->show($answer);

            return self::SUCCESS;
        });
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function show(array $state): void
    {
        $own = $state['enabled'] ?? null;
        $this->line('  Application: '.($own === true ? 'on' : ($own === false ? 'off' : 'no choice (backups are off by default)')));

        foreach (is_array($state['environments'] ?? null) ? $state['environments'] : [] as $environment) {
            if (! is_array($environment)) {
                continue;
            }

            $source = is_string($environment['source'] ?? null) ? (self::SOURCES[$environment['source']] ?? $environment['source']) : '';
            $this->line(sprintf('  %-20s %s  <fg=gray>%s</>', (string) ($environment['name'] ?? ''), ($environment['enabled'] ?? false) === true ? '<fg=green>on</>' : '<fg=red>off</>', $source));
        }
    }
}
