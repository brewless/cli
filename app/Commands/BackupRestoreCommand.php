<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

final class BackupRestoreCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'backup:restore {environment : The environment whose backup to restore}
        {--database= : The database to restore}
        {--bucket= : The bucket to restore}
        {--path=* : Only these files or prefixes of the bucket}
        {--point= : The recovery point (see backup:list); the newest when left out}
        {--to=new : Where to: new (a new resource, the default) or the name of a target}
        {--force= : Overwrite the database or bucket itself without asking; give its name}';

    protected $description = 'Restore a database or a bucket from a backup, into a new resource unless you say otherwise';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$kind, $name] = $this->source();
            $to = trim((string) ($this->option('to') ?: 'new'));
            $overwrite = $to === $name;

            [$backups, $slug, $environment] = $this->backupsOf();

            if ($overwrite && ! $this->mayOverwrite($kind, $name, $slug)) {
                $this->components->info('Nothing was restored.');

                return self::SUCCESS;
            }

            if (! $overwrite) {
                $this->line('  Restoring the '.$kind.' '.$name.' of '.$slug.' into '.($to === 'new' ? 'a new '.$kind : $to).'. Production is not touched.');
                $this->line('  A new resource runs, and costs, in your Scaleway project until you remove it.');
            }

            $operation = $backups->restore($environment, [
                'item' => ['kind' => $kind, 'name' => $name],
                'paths' => array_values(array_filter((array) $this->option('path'), static fn (mixed $path): bool => is_string($path) && $path !== '')),
                'point' => $this->point($this->option('point')),
                'to' => $to,
                'overwrite' => $overwrite,
                'confirm' => $overwrite ? $name : null,
                'key' => $this->idempotencyKey(),
            ]);

            $operation = $this->followOperation($backups, $operation);
            $this->mustHaveSucceeded($operation, 'The restore');

            $result = is_array($operation['result'] ?? null) ? $operation['result'] : [];
            $this->components->info(is_string($result['summary'] ?? null) ? $result['summary'] : 'The restore is done.');

            if (is_string($result['target']['name'] ?? null)) {
                $this->line('  Restored into: '.$result['target']['name']);
            }

            if (is_string($result['next'] ?? null)) {
                $this->line('  '.$result['next']);
            }

            return self::SUCCESS;
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function source(): array
    {
        $database = trim((string) $this->option('database'));
        $bucket = trim((string) $this->option('bucket'));

        if (($database === '') === ($bucket === '')) {
            throw new RuntimeException('Say what to restore: --database=<name> or --bucket=<name>, one of the two.');
        }

        if ($database !== '' && array_filter((array) $this->option('path')) !== []) {
            throw new RuntimeException('--path picks files of a bucket; a database is restored whole.');
        }

        return $database !== '' ? ['database', $database] : ['bucket', $bucket];
    }

    /**
     * Overwriting is only done with a confirmation that names what it overwrites.
     */
    private function mayOverwrite(string $kind, string $name, string $slug): bool
    {
        $this->components->warn('This overwrites the '.$kind.' '.$name.' of '.$slug.' itself with the backup. What changed since that point is lost.');
        $this->line('  A snapshot of the '.$kind.' as it is now is taken first.');

        $force = $this->option('force');

        if (is_string($force) && $force !== '') {
            if ($force !== $name) {
                throw new RuntimeException('--force names '.$force.', but the restore overwrites '.$name.'. Give the name of what it overwrites.');
            }

            return true;
        }

        return $this->ask('Type the name of the '.$kind.' to overwrite it') === $name;
    }
}
