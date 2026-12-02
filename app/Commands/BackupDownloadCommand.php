<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

final class BackupDownloadCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'backup:download {environment : The environment whose backup to download from}
        {--database= : A database, as a .sql.zst dump}
        {--path= : One file of a bucket, by its key}
        {--bucket= : The bucket of --path, when the environment has more than one}
        {--point= : The recovery point (see backup:list); the newest when left out}
        {--output= : Where to save it; by default its own name in this folder}
        {--link : Only print the link, do not download}';

    protected $description = 'Download a database dump or a file from a backup, through a link into your own bucket';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $database = trim((string) $this->option('database'));
            $path = trim((string) $this->option('path'));

            if (($database === '') === ($path === '')) {
                throw new RuntimeException('Say what to download: --database=<name> or --path=<key>, one of the two.');
            }

            [$backups, $slug, $environment] = $this->backupsOf();
            $status = $backups->status($environment);
            $item = $database !== '' ? $this->item($status, $database, false) : $this->bucket($status);

            $this->line('  The runner in your Scaleway project writes it to your own bucket; it does not pass through Brewless.');

            $restore = $this->followRestore($backups, $backups->restore($environment, array_filter([
                'key' => $this->idempotencyKey(),
                'type' => $database !== '' ? 'database_download' : 'file_download',
                'point' => $this->point($this->option('point'), $status),
                'item' => (string) $item['id'],
                'paths' => $path === '' ? null : [$path],
            ], static fn (mixed $value): bool => $value !== null)));
            $this->mustHaveCompleted($restore, 'The download');

            $download = $backups->downloadLink((string) $restore['id']);

            if (! is_string($download['url'] ?? null) || ! str_starts_with($download['url'], 'https://')) {
                throw new RuntimeException('Brewless gave no link to download it from.');
            }

            $expires = $this->localMoment($download['expires_at'] ?? null);

            if ($this->option('link')) {
                $this->line($download['url']);
                $this->line('  The link works until '.$expires.'.');

                return self::SUCCESS;
            }

            $file = $this->target($restore, $slug);
            $this->save($download['url'], $file);

            $this->components->info('Saved to '.$file.(is_int($restore['bytes'] ?? null) ? ' ('.number_format($restore['bytes'] / 1048576, 1).' MB)' : '').'.');

            return self::SUCCESS;
        });
    }

    /**
     * The bucket --path is in: the one --bucket names, or the only one there is.
     *
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function bucket(array $status): array
    {
        $named = trim((string) $this->option('bucket'));

        if ($named !== '') {
            return $this->item($status, $named, true);
        }

        $buckets = array_values(array_filter($this->listOf($status['items'] ?? null), static fn (array $item): bool => ($item['kind'] ?? null) === 'bucket'));

        if (count($buckets) !== 1) {
            throw new RuntimeException($buckets === [] ? 'The backups of '.$this->argument('environment').' hold no bucket.' : 'Say which bucket the file is in: --bucket=<name>.');
        }

        return $buckets[0];
    }

    /**
     * @param  array<string, mixed>  $restore
     */
    private function target(array $restore, string $slug): string
    {
        $output = $this->option('output');

        if (is_string($output) && $output !== '') {
            return $output;
        }

        $name = basename(is_string($restore['target']['key'] ?? null) ? $restore['target']['key'] : '');

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1 ? $name : 'brewless-backup-'.$slug.'.download';
    }

    private function save(string $url, string $file): void
    {
        // Downloaded next to the target first, so a failed download never touches a file that is there already.
        $part = $file.'.part';

        try {
            $response = Http::connectTimeout(10)->timeout(3600)->sink($part)->get($url);
        } catch (ConnectionException) {
            @unlink($part);

            throw new RuntimeException('Could not reach your bucket to download it. Try again, or print the link with --link.');
        }

        if (! $response->successful()) {
            @unlink($part);

            throw new RuntimeException('Your bucket answered with an error ('.$response->status().'). The link may have expired; run the command again.');
        }

        chmod($part, 0600);

        if (! rename($part, $file)) {
            @unlink($part);

            throw new RuntimeException('Could not write '.$file.'.');
        }
    }
}
