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

    protected $description = 'List where the backups of the organisation go, with what each protects against';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $destinations = $this->destinationsApi()->destinations();

            if ($destinations === []) {
                $this->components->info('No backup destination yet. Backups by Brewless make their primary destination themselves; add a second one with: brewless backup:destination:add');

                return self::SUCCESS;
            }

            $this->table(['Name', 'Role', 'For', 'Where', 'Object Lock', 'Independent of production', 'State'], array_map(fn (array $destination): array => [
                $destination['name'] ?? '',
                $destination['role'] ?? '',
                is_string($destination['environment'] ?? null) ? $destination['environment'] : 'every environment',
                trim(($destination['kind'] ?? '').' '.($destination['region'] ?? '').' '.($destination['bucket'] ?? '').(is_string($destination['prefix'] ?? null) && $destination['prefix'] !== '' ? '/'.$destination['prefix'] : '')),
                ($destination['object_lock'] ?? false) === true ? (string) ($destination['lock_mode'] ?? 'on') : 'off',
                implode(', ', array_filter(is_array($destination['independence'] ?? null) ? $destination['independence'] : [], is_string(...))),
                ($destination['status'] ?? '').(is_string($destination['checked_at'] ?? null) ? ', tested '.$this->localMoment($destination['checked_at']) : ''),
            ], $destinations));

            foreach ($destinations as $destination) {
                if (is_string($destination['last_error'] ?? null) && $destination['last_error'] !== '') {
                    $this->components->warn(($destination['name'] ?? '').': '.$destination['last_error']);
                }
            }

            $this->line('  The credentials of a destination stay in your Secret Manager; Brewless keeps only where they are.');

            return self::SUCCESS;
        });
    }
}
