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
        {--to=new : new (a new database or bucket, the default), or the name of the database itself to overwrite it}
        {--prefix= : With --path and --to=<the bucket itself>: the folder in that bucket to restore the files under}
        {--region= : The region of the new database or bucket; that of the environment when left out}
        {--force= : Overwrite the database without asking; give its name}';

    protected $description = 'Restore a database or a bucket from a backup, into a new resource unless you say otherwise';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            [$bucket, $name] = $this->source();
            $paths = array_values(array_filter((array) $this->option('path'), static fn (mixed $path): bool => is_string($path) && $path !== ''));
            $to = trim((string) ($this->option('to') ?: 'new'));
            $sameBucket = $bucket && $to === $name;
            $overwrite = ! $bucket && $to === $name;

            if ($to !== 'new' && $to !== $name) {
                throw new RuntimeException('A restore goes into a new '.($bucket ? 'bucket' : 'database').' (--to=new), or over the '.($bucket ? 'bucket' : 'database').' itself (--to='.$name.'); never into another one.');
            }

            if ($sameBucket && ($paths === [] || trim((string) $this->option('prefix')) === '')) {
                throw new RuntimeException('Into the bucket itself only some files go, under a folder of their own: give --path and --prefix=<folder>.');
            }

            [$backups, $slug, $environment] = $this->backupsOf();
            $status = $backups->status($environment);
            $item = $this->item($status, $name, $bucket);
            $point = $this->point($this->option('point'), $status);

            if ($overwrite && ! $this->mayOverwrite($name, $slug, 'Type the name of the database to overwrite it')) {
                $this->components->info('Nothing was restored.');

                return self::SUCCESS;
            }

            if (! $overwrite) {
                $this->line('  Restoring the '.($bucket ? 'bucket' : 'database').' '.$name.' of '.$slug.' as of '.$point.' into '.($sameBucket ? $name.'/'.$this->option('prefix') : 'a new '.($bucket ? 'bucket' : 'database')).'. Production is not touched.');
                $this->line('  A new resource runs, and costs, in your Scaleway project until you remove it.');
            }

            $restore = $backups->restore($environment, array_filter([
                'key' => $this->idempotencyKey(),
                'type' => match (true) {
                    $overwrite => 'database_existing',
                    ! $bucket => 'database_new',
                    $paths === [] => 'bucket',
                    default => 'files',
                },
                'point' => $point,
                'item' => (string) $item['id'],
                'paths' => $paths,
                'target' => array_filter([
                    'region' => $this->option('region') ?: null,
                    'prefix' => $sameBucket ? (string) $this->option('prefix') : null,
                    'same_bucket' => $sameBucket ?: null,
                ], static fn (mixed $value): bool => $value !== null),
                'confirm' => $overwrite ? $name : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== []));

            // An overwrite waits for its second confirmation; nothing has started yet.
            if (($restore['status'] ?? '') === 'awaiting_confirmation') {
                if (! $this->mayOverwrite($name, $slug, 'Type the name once more to start the overwrite')) {
                    $this->components->info('Nothing was restored. The request lapses by itself.');

                    return self::SUCCESS;
                }

                // Writing over the database also asks for a code Brewless mails you (BL-398).
                $restore = $this->confirmingItIsYou($backups, fn (): array => $backups->confirmRestore((string) $restore['id'], $name));
            }

            $restore = $this->followRestore($backups, $restore);
            $this->mustHaveCompleted($restore, 'The restore');

            $this->components->info('The restore is done.');

            if (is_string($restore['target']['name'] ?? null)) {
                $this->line('  Restored into: '.$restore['target']['name']);
            }

            if (($restore['can_switch_over'] ?? false) === true) {
                $this->line('  Check it, then point '.$slug.' at it from the Backups tab in the console.');
            }

            return self::SUCCESS;
        });
    }

    /**
     * @return array{0: bool, 1: string} whether it is a bucket, and its name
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

        return $database !== '' ? [false, $database] : [true, $bucket];
    }

    /**
     * Overwriting is only done with a confirmation that names what it
     * overwrites: asked twice, once per call, or given once to --force.
     */
    private function mayOverwrite(string $name, string $slug, string $question): bool
    {
        $force = $this->option('force');

        if (is_string($force) && $force !== '') {
            if ($force !== $name) {
                throw new RuntimeException('--force names '.$force.', but the restore overwrites '.$name.'. Give the name of what it overwrites.');
            }

            return true;
        }

        $this->components->warn('This overwrites the database '.$name.' of '.$slug.' itself with the backup. What changed since that point is lost.');

        return $this->ask($question) === $name;
    }
}
