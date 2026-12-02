<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use LaravelZero\Framework\Commands\Command;

final class BackupVerifyCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'backup:verify {environment : The environment whose backups to check}
        {--full : Read every byte of every destination, not a sample}';

    protected $description = 'Check the backups of an environment with restic: the structure and a sample of the data, or all of it';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $full = (bool) $this->option('full');

            $run = $backups->verify($environment, $full, $this->idempotencyKey());

            $this->components->info('Checking the backups of '.$slug.': '.($full ? 'every byte, which reads the whole repository and can take hours' : 'the structure and a sample of the data').'.');
            $this->line('  The check runs in your Scaleway project and reads from your destinations; reading another region costs egress there.');

            $run = $this->followRun($backups, $environment, $run);
            $this->runItems($run);

            if (($run['status'] ?? '') !== 'successful') {
                return self::FAILURE;
            }

            $this->components->info('The backups of '.$slug.' are sound.');

            return self::SUCCESS;
        });
    }
}
