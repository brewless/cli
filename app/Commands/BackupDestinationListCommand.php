<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\FindsBackupDestinations;
use App\Commands\Concerns\ShowsLocalTimes;
use LaravelZero\Framework\Commands\Command;

final class BackupDestinationListCommand extends Command
{
    use FindsBackupDestinations;
    use ShowsLocalTimes;

    protected $signature = 'backup:destination:list';

    protected $description = 'List the second places the backups of the organisation go to';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $destinations = $this->destinationsApi()->destinations();

            if ($destinations === []) {
                $this->components->info('No second backup destination yet. Backups by Brewless make their primary destination themselves; add another with: brewless backup:destination:add');

                return self::SUCCESS;
            }

            $this->table(['Name', 'Where', 'Object Lock', 'State'], array_map(fn (array $destination): array => [
                $destination['name'] ?? '',
                trim(($destination['kind'] ?? '').' '.($destination['region'] ?? '').' '.($destination['bucket'] ?? '').(is_string($destination['prefix'] ?? null) && $destination['prefix'] !== '' ? '/'.$destination['prefix'] : '')),
                ($destination['object_lock'] ?? false) === true ? (string) ($destination['lock_mode'] ?? 'on') : 'off',
                ($destination['status'] ?? '').(is_string($destination['checked_at'] ?? null) ? ', tested '.$this->localMoment($destination['checked_at']) : ''),
            ], $destinations));

            foreach ($destinations as $destination) {
                if (is_string($destination['last_error'] ?? null) && $destination['last_error'] !== '') {
                    $this->components->warn(($destination['name'] ?? '').': '.$destination['last_error']);
                }
            }

            $this->line('  Each environment\'s primary destination shows with: brewless backup:status <environment>');

            return self::SUCCESS;
        });
    }
}
