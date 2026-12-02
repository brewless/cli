<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Support\Backups;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What the backup commands share: the environment they work on, following a
 * run or an operation until it ends, and the words for a run's state.
 */
trait ManagesBackups
{
    use ShowsLocalTimes;
    use TalksToBrewless;

    private const array RUN_STATES = [
        'pending' => '<fg=yellow>waiting to start</>',
        'running' => '<fg=yellow>running</>',
        'verifying' => '<fg=yellow>checking the new snapshots</>',
        'successful' => '<fg=green>successful</>',
        'partial' => '<fg=red>partial: at least one item failed</>',
        'failed' => '<fg=red>failed</>',
        'overdue' => '<fg=red>overdue</>',
        'restoring' => '<fg=yellow>restoring</>',
        'restore_verified' => '<fg=green>restore verified</>',
    ];

    /**
     * The backups of the environment the command was given, with its slug and id.
     *
     * @return array{0: Backups, 1: string, 2: string}
     */
    protected function backupsOf(): array
    {
        $project = $this->project();
        $api = $this->api($project->organisation);
        $slug = (string) $this->argument('environment');
        ['environment' => $environment] = $this->environment($api, $project, $slug);

        return [new Backups($api), $slug, (string) $environment['id']];
    }

    /**
     * A key that makes a retried request start one thing, not two.
     */
    protected function idempotencyKey(): string
    {
        return 'cli-'.Str::lower(Str::random(24));
    }

    /**
     * A recovery point as the user wrote it: the run id, with or without run:.
     */
    protected function point(mixed $point): ?string
    {
        if (! is_string($point) || trim($point) === '' || trim($point) === 'latest') {
            return null;
        }

        return str_starts_with(trim($point), 'run:') ? trim($point) : 'run:'.trim($point);
    }

    protected function runState(mixed $status): string
    {
        return is_string($status) ? (self::RUN_STATES[$status] ?? $status) : 'unknown';
    }

    /**
     * Follow a run of the runner until it ends, saying each state once.
     *
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    protected function followRun(Backups $backups, string $environment, array $run): array
    {
        $last = null;

        while (true) {
            if (($run['status'] ?? null) !== $last) {
                $last = $run['status'] ?? null;
                $this->line('  '.$this->runState($last));
            }

            if (in_array($run['status'] ?? '', ['successful', 'partial', 'failed'], true)) {
                return $run;
            }

            Sleep::for(10)->seconds();

            $run = $backups->runOf($environment, (string) $run['id']) ?: $run;
        }
    }

    /**
     * What each item of a finished run came to, and its error.
     *
     * @param  array<string, mixed>  $run
     */
    protected function runItems(array $run): void
    {
        foreach (is_array($run['items'] ?? null) ? $run['items'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $ok = ($item['status'] ?? '') === 'successful';
            $this->line('  '.($ok ? '<fg=green>✓</>' : '<fg=red>✗</>').' '.($item['name'] ?? '').' ('.($item['kind'] ?? '').')'
                .(! $ok && is_string($item['error']['message'] ?? null) ? ': '.$item['error']['message'] : ''));
        }

        if (is_string($run['error']['message'] ?? null)) {
            $this->components->error($run['error']['message']);
        }
    }

    /**
     * Follow an operation (a restore, a download) until it ends; its steps
     * are printed as they finish. Stopping to follow it stops nothing.
     *
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    protected function followOperation(Backups $backups, array $operation): array
    {
        $printed = [];

        while (true) {
            foreach (is_array($operation['steps'] ?? null) ? $operation['steps'] : [] as $step) {
                $name = (string) ($step['label'] ?? $step['name'] ?? '');

                if (($step['status'] ?? '') === 'succeeded' && ! isset($printed[$name])) {
                    $printed[$name] = true;
                    $this->line('  <fg=green>✓</> '.$name);
                }
            }

            if (in_array($operation['status'] ?? '', ['succeeded', 'failed', 'cancelled'], true)) {
                return $operation;
            }

            Sleep::for(5)->seconds();

            $operation = $backups->operation((string) $operation['id']) ?: $operation;
        }
    }

    /**
     * Throw the error of an operation that did not succeed.
     *
     * @param  array<string, mixed>  $operation
     */
    protected function mustHaveSucceeded(array $operation, string $what): void
    {
        if (($operation['status'] ?? '') !== 'succeeded') {
            throw new RuntimeException(is_string($operation['error_message'] ?? null) ? $operation['error_message'] : $what.' did not finish.');
        }
    }
}
