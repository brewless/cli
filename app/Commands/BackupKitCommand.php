<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

final class BackupKitCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'backup:kit {environment : The environment whose Recovery Kit to download}
        {--output= : The zip to write; default recovery-kit-<environment>.zip}';

    protected $description = 'Download the Recovery Kit: everything needed to restore without Brewless, except the recovery key';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $kit = $backups->kit($environment);

            if (($kit['available'] ?? false) !== true) {
                throw new RuntimeException('There is no Recovery Kit for '.$slug.' yet: the runner writes it after the first successful backup.');
            }

            $output = $this->option('output');
            $file = is_string($output) && $output !== '' ? $output : 'recovery-kit-'.$slug.'.zip';
            $hash = $backups->downloadKit($environment, $file);

            $this->components->info('Wrote the Recovery Kit of '.$slug.' to '.$file.(is_string($hash) ? ' ('.$hash.')' : '').'.');
            $this->line('  Unzip it and start with RECOVERY.md. It holds no key: keep the recovery key apart from it, in a password manager or a safe.');

            return self::SUCCESS;
        });
    }
}
