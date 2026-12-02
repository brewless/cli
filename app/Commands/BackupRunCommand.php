<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use LaravelZero\Framework\Commands\Command;

final class BackupRunCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'backup:run {environment : The environment to back up}
        {--wait : Follow the run until it ends}';

    protected $description = 'Back an environment up now, in your own cloud account';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $run = $backups->run($environment, $this->idempotencyKey());

            $this->components->info('A backup of '.$slug.' was started in your Scaleway project.');

            if (! $this->option('wait')) {
                $this->line('  Follow it with: brewless backup:status '.$slug);

                return self::SUCCESS;
            }

            $run = $this->followRun($backups, $environment, $run);
            $this->runItems($run);

            return ($run['status'] ?? '') === 'successful' ? self::SUCCESS : self::FAILURE;
        });
    }
}
