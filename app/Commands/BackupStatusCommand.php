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
        'partial' => '<fg=yellow>partly protected</>',
        'setting_up' => '<fg=yellow>being set up</>',
        'off' => '<fg=red>not protected</>',
    ];

    /** Why an environment is not fully protected, in words. */
    private const array REASONS = [
        'no_success_yet' => 'No backup has succeeded yet.',
        'overdue' => 'No backup succeeded in time.',
        'unsupported_items' => 'Some items cannot be backed up yet.',
        'failing_items' => 'Some items failed in the last run.',
    ];

    protected $signature = 'backup:status {environment : The environment whose backups to show}';

    protected $description = 'Show the backups of an environment: last run, protection, schedule and what is backed up where';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $status = $backups->status($environment);
            $policy = is_array($status['policy'] ?? null) ? $status['policy'] : [];
            $setup = is_array($status['setup'] ?? null) ? $status['setup'] : [];
            $level = is_string($status['protection']['level'] ?? null) ? $status['protection']['level'] : 'off';

            if ($level === 'off') {
                $this->components->info('Backups by Brewless are off for '.$slug.'.');
                $this->line('  Switch them on under backup: in brewless.yml, or in the console on the Backups tab, then run: brewless deploy '.$slug);

                return self::SUCCESS;
            }

            $runs = array_values(array_filter($this->listOf($status['history'] ?? null), static fn (array $run): bool => ($run['kind'] ?? null) === 'backup'));
            $last = $runs[0] ?? null;
            $overdue = is_string($setup['overdue_since'] ?? null);

            $this->newLine();
            $this->line('  Backups of <options=bold>'.$slug.'</>: '.(self::PROTECTION[$level] ?? $level));
            $this->newLine();
            $this->components->twoColumnDetail('Last run', $last === null ? 'none yet' : $this->localMoment($last['finished_at'] ?? $last['started_at'] ?? null).', '.$this->runState($last['status'] ?? null));
            $this->components->twoColumnDetail('Last success', $this->localMoment($setup['last_success_at'] ?? null) ?: 'none yet');
            $this->components->twoColumnDetail('Schedule', $this->scheduleLine(is_array($policy['schedule'] ?? null) ? $policy['schedule'] : [], $policy['timezone'] ?? null));
            $this->components->twoColumnDetail('Keeps', $this->retention(is_array($policy['retention'] ?? null) ? $policy['retention'] : []));
            $this->components->twoColumnDetail('Object Lock', in_array($policy['lock_mode'] ?? 'none', ['governance', 'compliance'], true) ? (string) $policy['lock_mode'] : 'off');
            $this->components->twoColumnDetail('Variables in the backup', ($policy['include_secrets'] ?? true) === false ? 'no' : 'yes');
            $this->components->twoColumnDetail('Recovery key stored', is_string($status['recovery_key']['confirmed_at'] ?? null) ? $this->localMoment($status['recovery_key']['confirmed_at']) : '<fg=red>not confirmed</>');

            if (is_int($status['estimate']['total'] ?? null)) {
                $this->components->twoColumnDetail('Estimate', 'about €'.number_format($status['estimate']['total'] / 100, 2).' a month, paid to your provider');
            }

            $items = $this->listOf($status['items'] ?? null);

            if ($items !== []) {
                $this->newLine();
                $this->table(['Item', 'Kind', 'State'], array_map(static fn (array $item): array => [
                    $item['name'] ?? '',
                    $item['kind'] ?? '',
                    ($item['state'] ?? '').(is_string($item['reason'] ?? null) ? ' ('.$item['reason'].')' : ''),
                ], $items));
            }

            $destinations = $this->listOf($status['destinations'] ?? null);

            if ($destinations !== []) {
                $this->table(['Destination', 'Role', 'Where', 'State'], array_map(static fn (array $destination): array => [
                    $destination['name'] ?? '',
                    $destination['role'] ?? '',
                    trim(($destination['kind'] ?? '').' '.($destination['region'] ?? '')),
                    $destination['status'] ?? '',
                ], $destinations));
            }

            foreach (is_array($status['protection']['reasons'] ?? null) ? $status['protection']['reasons'] : [] as $reason) {
                if (is_string($reason) && isset(self::REASONS[$reason]) && $reason !== 'overdue') {
                    $this->components->warn(self::REASONS[$reason]);
                }
            }

            if (($status['recovery_key']['needed'] ?? false) === true) {
                $this->components->warn('Store a recovery key, or nobody can read these backups once the key in your Secret Manager is gone: brewless backup:recovery-key '.$slug);
            }

            if ($overdue || in_array($last['status'] ?? null, ['failed', 'partial'], true)) {
                $this->components->error($overdue
                    ? 'No backup succeeded in time: the backups of '.$slug.' are overdue.'
                    : 'The last run did not succeed'.(is_string($last['error_message'] ?? null) ? ': '.$last['error_message'] : '.'));

                return self::FAILURE;
            }

            return self::SUCCESS;
        });
    }

    /**
     * @param  array<string, mixed>  $schedule
     */
    private function scheduleLine(array $schedule, mixed $timezone): string
    {
        $zone = is_string($timezone) ? ' ('.$timezone.')' : '';

        return match ($schedule['kind'] ?? null) {
            'daily' => 'daily at '.($schedule['at'] ?? '?').$zone,
            'hourly' => 'hourly at minute '.($schedule['minute'] ?? 0).$zone,
            default => 'unknown',
        };
    }

    /**
     * @param  array<string, mixed>  $retention
     */
    private function retention(array $retention): string
    {
        $parts = [];

        foreach (['last', 'hourly', 'daily', 'weekly', 'monthly', 'yearly'] as $key) {
            if (is_int($retention[$key] ?? null) && $retention[$key] > 0) {
                $parts[] = $retention[$key].' '.$key;
            }
        }

        return $parts === [] ? 'unknown' : implode(', ', $parts);
    }
}
