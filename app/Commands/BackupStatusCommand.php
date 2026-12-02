<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use LaravelZero\Framework\Commands\Command;

final class BackupStatusCommand extends Command
{
    use ManagesBackups;

    private const array PROTECTION = [
        'protected' => '<fg=green>protected</>',
        'partly' => '<fg=yellow>partly protected</>',
        'unprotected' => '<fg=red>not protected</>',
    ];

    protected $signature = 'backup:status {environment : The environment whose backups to show}';

    protected $description = 'Show the backups of an environment: last run, next run, protection and warnings';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $status = $backups->status($environment);

            if (($status['enabled'] ?? false) !== true) {
                $this->components->info('Backups by Brewless are off for '.$slug.'.');
                $this->line('  Switch them on under backup: in brewless.yml, or for test environments in the console, then run: brewless deploy '.$slug);

                return self::SUCCESS;
            }

            $protection = is_string($status['protection'] ?? null) ? $status['protection'] : 'unprotected';
            $last = is_array($status['last_run'] ?? null) ? $status['last_run'] : null;

            $this->newLine();
            $this->line('  Backups of <options=bold>'.$slug.'</>: '.(self::PROTECTION[$protection] ?? $protection));
            $this->newLine();
            $this->components->twoColumnDetail('Last run', $last === null ? 'none yet' : $this->localMoment($last['finished_at'] ?? $last['started_at'] ?? null).', '.$this->runState($last['status'] ?? null));
            $this->components->twoColumnDetail('Last success', $this->localMoment($status['last_success_at'] ?? null) ?: 'none yet');
            $this->components->twoColumnDetail('Next run', $this->localMoment($status['next_run_at'] ?? null) ?: 'not planned');
            $this->components->twoColumnDetail('Schedule', $this->scheduleLine(is_array($status['schedule'] ?? null) ? $status['schedule'] : []));
            $this->components->twoColumnDetail('Keeps', $this->retention(is_array($status['retention'] ?? null) ? $status['retention'] : []));
            $this->components->twoColumnDetail('Object Lock', is_array($status['lock'] ?? null) ? ($status['lock']['mode'] ?? '').', '.($status['lock']['days'] ?? '?').' days' : 'off');
            $this->components->twoColumnDetail('Variables in the backup', ($status['secrets'] ?? true) === false ? 'no' : 'yes');
            $this->components->twoColumnDetail('Recovery key stored', is_string($status['recovery_key_confirmed_at'] ?? null) ? $this->localMoment($status['recovery_key_confirmed_at']) : '<fg=red>not confirmed</>');

            if (is_int($status['estimate']['monthly_cents'] ?? null)) {
                $this->components->twoColumnDetail('Estimate', 'about €'.number_format($status['estimate']['monthly_cents'] / 100, 2).' a month, paid to your provider');
            }

            $items = array_values(array_filter(is_array($status['items'] ?? null) ? $status['items'] : [], is_array(...)));

            if ($items !== []) {
                $this->newLine();
                $this->table(['Item', 'Kind', 'State'], array_map(static fn (array $item): array => [
                    $item['name'] ?? '',
                    $item['kind'] ?? '',
                    ($item['state'] ?? '').(is_string($item['reason'] ?? null) ? ' ('.$item['reason'].')' : ''),
                ], $items));
            }

            $destinations = array_values(array_filter(is_array($status['destinations'] ?? null) ? $status['destinations'] : [], is_array(...)));

            if ($destinations !== []) {
                $this->table(['Destination', 'Role', 'Where', 'State'], array_map(static fn (array $destination): array => [
                    $destination['name'] ?? '',
                    $destination['role'] ?? '',
                    trim(($destination['kind'] ?? '').' '.($destination['region'] ?? '')),
                    $destination['status'] ?? '',
                ], $destinations));
            }

            foreach (is_array($status['warnings'] ?? null) ? $status['warnings'] : [] as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $this->components->warn($warning);
                }
            }

            if (($status['overdue'] ?? false) === true || in_array($last['status'] ?? null, ['failed', 'partial'], true)) {
                $this->components->error(($status['overdue'] ?? false) === true ? 'No backup succeeded in time: the backups of '.$slug.' are overdue.' : 'The last run did not succeed. See it with: brewless backup:list '.$slug);

                return self::FAILURE;
            }

            return self::SUCCESS;
        });
    }

    /**
     * @param  array<string, mixed>  $schedule
     */
    private function scheduleLine(array $schedule): string
    {
        $zone = is_string($schedule['timezone'] ?? null) ? ' ('.$schedule['timezone'].')' : '';

        return match ($schedule['kind'] ?? null) {
            'daily' => 'daily at '.($schedule['at'] ?? '?').$zone,
            'hourly' => 'hourly at minute '.($schedule['minute'] ?? 0).$zone,
            'cron' => 'cron '.($schedule['expression'] ?? '?').$zone,
            default => 'unknown',
        };
    }

    /**
     * @param  array<string, mixed>  $retention
     */
    private function retention(array $retention): string
    {
        $parts = [];

        foreach (['last' => 'last', 'hourly' => 'hourly', 'daily' => 'daily', 'weekly' => 'weekly', 'monthly' => 'monthly', 'yearly' => 'yearly'] as $key => $word) {
            if (is_int($retention[$key] ?? null) && $retention[$key] > 0) {
                $parts[] = $retention[$key].' '.$word;
            }
        }

        return $parts === [] ? 'unknown' : implode(', ', $parts);
    }
}
