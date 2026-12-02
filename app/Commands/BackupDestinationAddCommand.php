<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\FindsBackupDestinations;
use App\Support\SecretManager;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

final class BackupDestinationAddCommand extends Command
{
    use FindsBackupDestinations;

    /** Endpoints known without asking. */
    private const array ENDPOINTS = [
        'bunny' => ['https://storage.bunnycdn.com', 'de', true],
    ];

    protected $signature = 'backup:destination:add {name : A name to know it by, such as "Bunny DE"}
        {--kind=s3 : s3 (any S3-compatible service), bunny or scaleway (a bucket in another Scaleway account)}
        {--endpoint= : The S3 endpoint, https://...}
        {--region= : The region of the bucket}
        {--bucket= : The bucket}
        {--prefix= : A folder in the bucket; default the application and environment}
        {--environment= : Only for this environment; every environment of the organisation when left out}
        {--path-style : Address the bucket in the path rather than the host name}
        {--no-tls-verify : Do not check the endpoint\'s certificate}
        {--object-lock : The bucket has Object Lock on}';

    protected $description = 'Add a second place for backups; its credentials go straight into your Secret Manager';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $kind = (string) $this->option('kind');

            if (! in_array($kind, ['s3', 'bunny', 'scaleway'], true)) {
                throw new RuntimeException('--kind is s3, bunny or scaleway.');
            }

            [$endpoint, $region, $pathStyle] = self::ENDPOINTS[$kind] ?? [null, null, false];
            $endpoint = (string) ($this->option('endpoint') ?: $endpoint ?: ($kind === 'scaleway' && $this->option('region') ? 'https://s3.'.$this->option('region').'.scw.cloud' : ''));
            $region = (string) ($this->option('region') ?: $region);
            $bucket = (string) $this->option('bucket');

            if (! str_starts_with($endpoint, 'https://')) {
                throw new RuntimeException('Give the endpoint, starting with https://: --endpoint=https://...');
            }

            if ($bucket === '' || $region === '') {
                throw new RuntimeException('Give the bucket and its region: --bucket=<name> --region=<region>');
            }

            // The key of this machine is needed to write the credentials; fail before anything is made without one.
            $scalewayKey = SecretManager::key();
            [$accessKey, $secretKey] = $this->credentials();

            $backups = $this->destinationsApi();
            $destination = $backups->addDestination([
                'name' => (string) $this->argument('name'),
                'kind' => $kind,
                'environment_id' => $this->environmentId($this->option('environment')),
                'endpoint' => $endpoint,
                'region' => $region,
                'bucket' => $bucket,
                'prefix' => $this->option('prefix') ?: null,
                'path_style' => $pathStyle || (bool) $this->option('path-style'),
                'tls_verify' => ! $this->option('no-tls-verify'),
                'object_lock' => (bool) $this->option('object-lock'),
            ]);

            $stored = [];

            foreach (is_array($destination['secrets'] ?? null) ? $destination['secrets'] : [] as $secret) {
                $secrets = new SecretManager($scalewayKey, (string) $secret['region'], (string) $secret['project_id']);
                $id = $secrets->find((string) $secret['name']) ?? $secrets->create((string) $secret['name'], (string) $secret['path']);
                $revision = $secrets->write($id, (string) json_encode(['access_key' => $accessKey, 'secret_key' => $secretKey], JSON_THROW_ON_ERROR));

                $stored[] = ['project_id' => (string) $secret['project_id'], 'region' => (string) $secret['region'], 'secret_id' => $id, 'revision' => $revision];
            }

            if ($stored === []) {
                throw new RuntimeException('Brewless named no Secret Manager to keep the credentials in. Nothing was written.');
            }

            $backups->storedCredentials((string) $destination['id'], $stored);

            $this->components->info('Added '.$destination['name'].'. Its credentials are in your Secret Manager ('.count($stored).' '.(count($stored) === 1 ? 'project' : 'projects').'); Brewless did not see them.');
            $this->line('  Test it with: brewless backup:destination:test '.escapeshellarg((string) $destination['name']));

            if (! $this->option('object-lock')) {
                $this->components->warn('Without Object Lock, whoever holds this key can delete the backups in it.');
            }

            return self::SUCCESS;
        });
    }

    /**
     * The key of the destination: from BREWLESS_BACKUP_ACCESS_KEY and
     * BREWLESS_BACKUP_SECRET_KEY in a pipeline, else asked without echo.
     *
     * @return array{0: string, 1: string}
     */
    private function credentials(): array
    {
        $access = getenv('BREWLESS_BACKUP_ACCESS_KEY');
        $secret = getenv('BREWLESS_BACKUP_SECRET_KEY');

        if (is_string($access) && $access !== '' && is_string($secret) && $secret !== '') {
            return [$access, $secret];
        }

        $access = (string) $this->secret('Access key of the destination');
        $secret = (string) $this->secret('Secret key of the destination');

        if ($access === '' || $secret === '') {
            throw new RuntimeException('Give both the access key and the secret key of the destination.');
        }

        return [$access, $secret];
    }
}
