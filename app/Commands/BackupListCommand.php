<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use LaravelZero\Framework\Commands\Command;

final class BackupListCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'backup:list {environment : The environment whose recovery points to list}';

    protected $description = 'List the recovery points of an environment, per destination';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $destinations = $backups->points($environment);

            if ($destinations === []) {
                $this->components->info($slug.' has no recovery point yet. Make one with: brewless backup:run '.$slug);

                return self::SUCCESS;
            }

            foreach ($destinations as $entry) {
                $destination = is_array($entry['destination'] ?? null) ? $entry['destination'] : [];
                $points = array_values(array_filter(is_array($entry['points'] ?? null) ? $entry['points'] : [], is_array(...)));

                $this->newLine();
                $this->line('  <options=bold>'.($destination['name'] ?? '').'</> ('.trim(($destination['role'] ?? '').', '.($destination['kind'] ?? '').' '.($destination['region'] ?? ''), ', ').')');

                if ($points === []) {
                    $this->line('  No recovery point here yet.');

                    continue;
                }

                $this->table(['Point', 'Taken', 'Items', 'Pinned'], array_map(fn (array $point): array => [
                    $point['point'] ?? '',
                    $this->localMoment($point['taken_at'] ?? null),
                    implode(', ', array_map(static fn (mixed $item): string => is_array($item) ? (string) ($item['name'] ?? '') : '', is_array($point['items'] ?? null) ? $point['items'] : [])),
                    ($point['pinned'] ?? false) === true ? 'yes' : '',
                ], $points));
            }

            $this->line('  Restore one with: brewless backup:restore '.$slug.' --database=<name> --point=<point>');

            return self::SUCCESS;
        });
    }
}
