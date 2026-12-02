<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\Backups;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;

final class BackupRunCommand extends Command
{
    use ManagesBackups;

    /** States a run leaves on its own. */
    private const array UNDER_WAY = ['pending', 'running', 'verifying'];

    protected $signature = 'backup:run {environment : The environment to back up}
        {--wait : Follow the run until it ends}';

    protected $description = 'Back an environment up now, in your own cloud account';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $started = $backups->run($environment);

            $this->components->info('A backup of '.$slug.' was started in your Scaleway project.');

            if (! $this->option('wait')) {
                $this->line('  Follow it with: brewless backup:status '.$slug);

                return self::SUCCESS;
            }

            if (! is_string($started['job_run_id'] ?? null) || $started['job_run_id'] === '') {
                $this->line('  Brewless named no run to follow. Follow it with: brewless backup:status '.$slug);

                return self::SUCCESS;
            }

            $run = $this->follow($backups, $environment, $started['job_run_id']);

            // The runner's overlap guard: another run was already under way, so this one did nothing.
            if (($run['error_code'] ?? null) === 'refused_overlap') {
                $this->components->info('Another backup of '.$slug.' was already running, so this one did not start. Follow that one with: brewless backup:status '.$slug);

                return self::SUCCESS;
            }

            if (is_string($run['error_message'] ?? null) && $run['error_message'] !== '') {
                $this->components->error($run['error_message']);
            }

            return ($run['status'] ?? '') === 'successful' ? self::SUCCESS : self::FAILURE;
        });
    }

    /**
     * Follow the run the runner reports for this job run until it ends,
     * saying each state once. It shows in the history once the runner
     * reports it; until then it is waiting to start.
     *
     * @return array<string, mixed>
     */
    private function follow(Backups $backups, string $environment, string $jobRun): array
    {
        $last = null;

        while (true) {
            $run = ['status' => 'pending'];

            foreach ($this->listOf($backups->status($environment)['history'] ?? null) as $entry) {
                if (($entry['job_run_id'] ?? null) === $jobRun) {
                    $run = $entry;

                    break;
                }
            }

            if ($run['status'] !== $last) {
                $last = $run['status'];
                $this->line('  '.$this->runState($last));
            }

            if (! in_array($run['status'], self::UNDER_WAY, true)) {
                return $run;
            }

            Sleep::for(10)->seconds();
        }
    }
}
