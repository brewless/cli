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

            $this->line('  The runner in your Scaleway project writes it to your own bucket; it does not pass through Brewless.');

            $operation = $this->followOperation($backups, $backups->download($environment, [
                'item' => $database === '' ? null : ['kind' => 'database', 'name' => $database],
                'bucket' => $this->option('bucket') ?: null,
                'path' => $path === '' ? null : $path,
                'point' => $this->point($this->option('point')),
                'key' => $this->idempotencyKey(),
            ]));
            $this->mustHaveSucceeded($operation, 'The download');

            $download = is_array($operation['result']['download'] ?? null) ? $operation['result']['download'] : [];

            if (! is_string($download['url'] ?? null) || ! str_starts_with($download['url'], 'https://')) {
                throw new RuntimeException('Brewless gave no link to download it from.');
            }

            $expires = $this->localMoment($download['expires_at'] ?? null);

            if ($this->option('link')) {
                $this->line($download['url']);
                $this->line('  The link works until '.$expires.'.');

                return self::SUCCESS;
            }

            $file = $this->target($download, $slug);
            $this->save($download['url'], $file);

            $this->components->info('Saved to '.$file.(is_int($download['bytes'] ?? null) ? ' ('.number_format($download['bytes'] / 1048576, 1).' MB)' : '').'.');

            return self::SUCCESS;
        });
    }

    /**
     * @param  array<string, mixed>  $download
     */
    private function target(array $download, string $slug): string
    {
        $output = $this->option('output');

        if (is_string($output) && $output !== '') {
            return $output;
        }

        $name = basename(is_string($download['filename'] ?? null) ? $download['filename'] : '');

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
