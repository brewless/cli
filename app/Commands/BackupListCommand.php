<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use LaravelZero\Framework\Commands\Command;

final class BackupListCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'backup:list {environment : The environment whose recovery points to list}';

    protected $description = 'List the recovery points of an environment, newest first';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $status = $backups->status($environment);
            $points = $this->listOf($status['recovery_points'] ?? null);

            if ($points === []) {
                $this->components->info($slug.' has no recovery point yet. Make one with: brewless backup:run '.$slug);

                return self::SUCCESS;
            }

            $this->table(['Point', 'Taken', 'Result', 'Items', 'New data'], array_map(fn (array $point): array => [
                $point['run_id'] ?? '',
                $this->localMoment($point['finished_at'] ?? null),
                $this->runState($point['status'] ?? null),
                (string) ($point['items'] ?? ''),
                is_int($point['bytes_added'] ?? null) ? number_format($point['bytes_added'] / 1048576, 1).' MB' : '',
            ], $points));

            $destinations = array_map(static fn (array $destination): string => (string) ($destination['name'] ?? ''), $this->listOf($status['destinations'] ?? null));

            if ($destinations !== []) {
                $this->line('  Kept at: '.implode(', ', $destinations));
            }

            $this->line('  Restore one with: brewless backup:restore '.$slug.' --database=<name> --point=<point>');

            return self::SUCCESS;
        });
    }
}
