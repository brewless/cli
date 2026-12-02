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
        {--output= : The folder to write to; default brewless-recovery-kit-<environment>}';

    protected $description = 'Download the Recovery Kit: everything needed to restore without Brewless, except the recovery key';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $kit = $backups->kit($environment);
            $files = is_array($kit['files'] ?? null) ? $kit['files'] : [];

            if ($files === []) {
                throw new RuntimeException('There is no Recovery Kit for '.$slug.' yet: the runner writes it after the first successful backup.');
            }

            $output = $this->option('output');
            $folder = is_string($output) && $output !== '' ? rtrim($output, '/') : 'brewless-recovery-kit-'.$slug;

            if (! is_dir($folder) && ! mkdir($folder, 0700, true) && ! is_dir($folder)) {
                throw new RuntimeException('Could not make the folder '.$folder.'.');
            }

            $written = 0;

            // A name comes from the server, so it is kept to a plain name: nothing is written outside the folder.
            foreach ($files as $name => $content) {
                if (is_string($name) && is_string($content) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1) {
                    if (@file_put_contents($folder.'/'.$name, $content) === false) {
                        throw new RuntimeException('Could not write '.$folder.'/'.$name.'. The Recovery Kit in '.$folder.' is incomplete.');
                    }

                    $written++;
                }
            }

            $this->components->info('Wrote the Recovery Kit of '.$slug.' to '.$folder.' ('.$written.' files'.(is_string($kit['written_at'] ?? null) ? ', as of '.$this->localMoment($kit['written_at']) : '').').');
            $this->line('  Start with '.$folder.'/RECOVERY.md. It holds no key: keep the recovery key apart from it, in a password manager or a safe.');

            foreach (is_array($kit['links'] ?? null) ? $kit['links'] : [] as $link) {
                if (is_array($link) && is_string($link['url'] ?? null)) {
                    $this->line('  '.($link['name'] ?? '').': '.$link['url'].(is_string($link['sha256'] ?? null) ? ' (sha256 '.$link['sha256'].')' : ''));
                }
            }

            return self::SUCCESS;
        });
    }
}
