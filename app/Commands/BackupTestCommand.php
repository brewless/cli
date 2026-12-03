<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\Backups;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;

/**
 * A restore test now (BL-402): Brewless loads the newest backup into
 * temporary databases in your own Scaleway account, checks it, reads a
 * sample of every bucket back and removes what it made. Brewless refuses
 * a test that would cost more than the policy allows, before it makes
 * anything. What comes back is counts and table names, never a row.
 */
final class BackupTestCommand extends Command
{
    use ManagesBackups;

    /** Where a restore test ends. */
    private const array ENDS = ['verified', 'partial', 'failed'];

    private const array TEST_STATES = [
        'queued' => '<fg=yellow>waiting to start</>',
        'running' => '<fg=yellow>loading and checking</>',
        'verified' => '<fg=green>restore checked</>',
        'partial' => '<fg=red>partial: at least one check failed</>',
        'failed' => '<fg=red>failed</>',
    ];

    private const array CHECKS = [
        'restore' => 'loaded',
        'tables' => 'tables',
        'rows' => 'row counts',
        'extensions' => 'extensions',
        'sample' => 'objects read back',
    ];

    protected $signature = 'backup:test {environment : The environment whose newest backup to test}
        {--wait : Follow the test until it ends and show what every check found}';

    protected $description = 'Test a restore of an environment\'s newest backup, in your own cloud account';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$backups, $slug, $environment] = $this->backupsOf();
            $test = $backups->test($environment);

            $this->components->info('A restore test of '.$slug.' was started in your Scaleway project.');

            if (is_int($test['estimate_cents'] ?? null) && $test['estimate_cents'] > 0) {
                $this->line('  Estimate: at most € '.number_format($test['estimate_cents'] / 100, 2).' at Scaleway\'s list prices.');
            }

            if (! $this->option('wait')) {
                $this->line('  Follow it with: brewless backup:status '.$slug);

                return self::SUCCESS;
            }

            $test = $this->followTest($backups, $environment, (string) ($test['id'] ?? ''), $test);
            $this->checks($test);

            if (is_string($test['error_message'] ?? null) && $test['error_message'] !== '') {
                $this->components->error($test['error_message']);
            }

            return ($test['status'] ?? '') === 'verified' ? self::SUCCESS : self::FAILURE;
        });
    }

    /**
     * Follow the test on the environment's Backups tab until it ends,
     * saying each state once. Stopping to follow it stops nothing.
     *
     * @param  array<string, mixed>  $test
     * @return array<string, mixed>
     */
    private function followTest(Backups $backups, string $environment, string $id, array $test): array
    {
        $last = null;

        while (true) {
            if (($test['status'] ?? null) !== $last) {
                $last = $test['status'] ?? null;
                $this->line('  '.$this->testState($last));
            }

            if (in_array($test['status'] ?? null, self::ENDS, true)) {
                return $test;
            }

            Sleep::for(15)->seconds();

            foreach ($this->listOf($backups->status($environment)['restore_tests'] ?? null) as $entry) {
                if (($entry['id'] ?? null) === $id) {
                    $test = $entry;

                    break;
                }
            }
        }
    }

    /**
     * What every item's checks found: a count where there is one, and the
     * tables that were not right.
     *
     * @param  array<string, mixed>  $test
     */
    private function checks(array $test): void
    {
        foreach ($this->listOf($test['items'] ?? null) as $item) {
            $this->line('  <options=bold>'.($item['name'] ?? '?').'</> '.($item['status'] ?? ''));

            foreach ($this->listOf($item['checks'] ?? null) as $check) {
                $mark = match ($check['status'] ?? null) {
                    'passed' => '<fg=green>✓</>',
                    'failed' => '<fg=red>✗</>',
                    default => '<fg=yellow>–</>',
                };
                $parts = [];

                if (is_int($check['expected'] ?? null) && is_int($check['actual'] ?? null)) {
                    $parts[] = $check['actual'].' of '.$check['expected'];
                }

                if (is_string($check['reason'] ?? null) && $check['reason'] !== '') {
                    $parts[] = str_replace('_', ' ', $check['reason']);
                }

                $tables = array_filter(is_array($check['tables'] ?? null) ? $check['tables'] : [], is_string(...));

                if ($tables !== []) {
                    $parts[] = 'not right: '.implode(', ', $tables);
                }

                $name = is_string($check['name'] ?? null) ? (self::CHECKS[$check['name']] ?? $check['name']) : '?';
                $this->line('    '.$mark.' '.$name.($parts === [] ? '' : ' ('.implode('; ', $parts).')'));
            }
        }
    }

    private function testState(mixed $status): string
    {
        return is_string($status) ? (self::TEST_STATES[$status] ?? $status) : 'unknown';
    }
}
