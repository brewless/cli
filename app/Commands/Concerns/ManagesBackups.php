<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Support\ApiException;
use App\Support\Backups;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What the backup commands share: the environment they work on, its items
 * and recovery points by name, following a restore until it ends, and the
 * words for a run's state.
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

    /** How Brewless names a refusal that waits for a mailed code (BL-398). */
    private const string REAUTHENTICATION_REQUIRED = 'reauthentication_required';

    /** Where a restore stops moving on its own. */
    private const array RESTORE_ENDS = ['completed', 'failed', 'cancelled', 'expired', 'awaiting_review'];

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
     * Do the work; when Brewless first wants the person to confirm it is them
     * (a destructive backup action, BL-398), have a code mailed, ask for it
     * and do the work once more. Three wrong codes end the command.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    protected function confirmingItIsYou(Backups $backups, callable $work): mixed
    {
        try {
            return $work();
        } catch (ApiException $exception) {
            if ($exception->status !== 403 || $exception->error !== self::REAUTHENTICATION_REQUIRED) {
                throw $exception;
            }
        }

        if (! $this->input->isInteractive()) {
            throw new RuntimeException('Brewless asks you to confirm it is you with a code it mails you. Run the command again without --no-interaction.');
        }

        $backups->askCode();
        $this->line('  Brewless mailed you a six-digit code to confirm it is you. It works for 10 minutes.');

        for ($attempt = 1; ; $attempt++) {
            try {
                $backups->confirmCode((string) $this->ask('Code from the mail'));

                break;
            } catch (ApiException $exception) {
                if ($exception->status !== 422 || $attempt >= 3) {
                    throw $exception;
                }

                $this->components->warn($exception->getMessage());
            }
        }

        return $work();
    }

    /**
     * A key that makes a retried request start one thing, not two.
     */
    protected function idempotencyKey(): string
    {
        return 'cli-'.Str::lower(Str::random(24));
    }

    protected function runState(mixed $status): string
    {
        return is_string($status) ? (self::RUN_STATES[$status] ?? $status) : 'unknown';
    }

    /**
     * The recovery point to restore from: the runner's run id as the user
     * gave it (with or without run:), or the newest recovery point.
     *
     * @param  array<string, mixed>  $status  what Backups::status() answered
     */
    protected function point(mixed $point, array $status): string
    {
        $point = is_string($point) ? trim($point) : '';

        if ($point !== '' && $point !== 'latest') {
            return str_starts_with($point, 'run:') ? substr($point, 4) : $point;
        }

        $newest = $this->listOf($status['recovery_points'] ?? null)[0]['run_id'] ?? null;

        if (! is_string($newest) || $newest === '') {
            throw new RuntimeException('There is no recovery point yet. Make one with: brewless backup:run '.$this->argument('environment'));
        }

        return $newest;
    }

    /**
     * A backed-up item of the environment by its name: a bucket, or with
     * $bucket false anything else (a database).
     *
     * @param  array<string, mixed>  $status  what Backups::status() answered
     * @return array<string, mixed>
     */
    protected function item(array $status, string $name, bool $bucket): array
    {
        foreach ($this->listOf($status['items'] ?? null) as $item) {
            if (($item['name'] ?? null) === $name && (($item['kind'] ?? null) === 'bucket') === $bucket) {
                return $item;
            }
        }

        throw new RuntimeException('The backups of '.$this->argument('environment').' have no '.($bucket ? 'bucket' : 'database').' called '.$name.'. See them with: brewless backup:status '.$this->argument('environment'));
    }

    /**
     * Follow a restore until it ends; the steps of its operation are printed
     * as they finish. Stopping to follow it stops nothing.
     *
     * @param  array<string, mixed>  $restore
     * @return array<string, mixed>
     */
    protected function followRestore(Backups $backups, array $restore): array
    {
        $printed = [];

        while (true) {
            foreach ($this->listOf($restore['operation']['steps'] ?? null) as $step) {
                $name = (string) ($step['label'] ?? $step['name'] ?? '');

                if (($step['status'] ?? '') === 'succeeded' && ! isset($printed[$name])) {
                    $printed[$name] = true;
                    $this->line('  <fg=green>✓</> '.$name);
                }
            }

            if (in_array($restore['status'] ?? '', self::RESTORE_ENDS, true)) {
                return $restore;
            }

            Sleep::for(5)->seconds();

            $restore = $backups->restoreOf((string) $restore['id']) ?: $restore;
        }
    }

    /**
     * Say the warnings of a restore, and throw its error when it did not complete.
     *
     * @param  array<string, mixed>  $restore
     */
    protected function mustHaveCompleted(array $restore, string $what): void
    {
        foreach ($this->listOf($restore['warnings'] ?? null) as $warning) {
            if (is_string($warning['message'] ?? null)) {
                $this->components->warn($warning['message']);
            }
        }

        if (($restore['status'] ?? '') !== 'completed') {
            throw new RuntimeException(is_string($restore['error_message'] ?? null) && $restore['error_message'] !== ''
                ? $restore['error_message']
                : $what.' did not finish ('.($restore['status'] ?? 'unknown').').');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function listOf(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], is_array(...)));
    }
}
