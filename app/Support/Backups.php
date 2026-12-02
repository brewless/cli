<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every call the backup commands make to Brewless, in one place (BL-396).
 *
 * Brewless only ever sees names, sizes, times and restic ids here: backup
 * data, the credentials of a destination and the recovery key never pass
 * through it. Credentials go from this machine straight into the customer's
 * Secret Manager (see SecretManager), the recovery key comes back encrypted
 * with a key pair made on this machine (see RecoveryKeyPair), and a download
 * is a presigned link into the customer's own bucket.
 *
 * Each method names the request and the answer it expects; the answers are
 * the `data` of the api's envelope.
 */
final class Backups
{
    public function __construct(private readonly Api $api) {}

    /**
     * GET /api/environments/{environment}/backups
     *
     * @return array<string, mixed> {enabled, protection, setup, schedule{kind, at, minute, expression, timezone},
     *                              retention{last, hourly, daily, weekly, monthly, yearly}, lock{mode, days}|null, secrets,
     *                              last_run{id, status, trigger, started_at, finished_at, error{code, message}}|null,
     *                              last_success_at, next_run_at, overdue, items[{name, kind, state, reason}],
     *                              destinations[{id, name, role, kind, region, status}], estimate{monthly_cents, currency}|null,
     *                              recovery_key_confirmed_at, warnings[string]}
     */
    public function status(string $environment): array
    {
        return $this->data($this->api->get('/api/environments/'.$environment.'/backups'));
    }

    /**
     * GET /api/environments/{environment}/backups/points
     *
     * @return list<array<string, mixed>> [{destination{id, name, role, kind, region}, points[{point: "run:<id>", run_id, taken_at, pinned, items[{name, kind}]}]}]
     */
    public function points(string $environment): array
    {
        return $this->list($this->api->get('/api/environments/'.$environment.'/backups/points'));
    }

    /**
     * POST /api/environments/{environment}/backups/runs {key}: "Back up now".
     *
     * @return array<string, mixed> a run: {id, status, trigger, started_at, finished_at, items[{name, kind, status, error}], error{code, message}|null}
     */
    public function run(string $environment, string $key): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/runs', ['key' => $key, 'trigger' => 'cli']));
    }

    /**
     * GET /api/environments/{environment}/backups/runs/{run}
     *
     * @return array<string, mixed> a run, as run() returns it
     */
    public function runOf(string $environment, string $run): array
    {
        return $this->data($this->api->get('/api/environments/'.$environment.'/backups/runs/'.$run));
    }

    /**
     * POST /api/environments/{environment}/backups/verify {full, key}: restic check
     * with a read-data subset, or of everything with full.
     *
     * @return array<string, mixed> a run of the maintain job: {id, status, ...}, followed with runOf()
     */
    public function verify(string $environment, bool $full, string $key): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/verify', ['full' => $full, 'key' => $key]));
    }

    /**
     * POST /api/environments/{environment}/backups/restores
     * {item{kind: database|bucket, name}, paths[], point: "run:<id>"|null, to: "new"|<target name>, overwrite, confirm: <name>|null, key}
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> an operation (kind backup.restore): {id, status, steps[], result{summary, target{kind, name}}, error_message}
     */
    public function restore(string $environment, array $body): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/restores', $body));
    }

    /**
     * POST /api/environments/{environment}/backups/downloads
     * {item{kind: database, name}|null, bucket|null, path|null, point|null, key}
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> an operation (kind backup.dump) whose result holds
     *                              download{url, filename, bytes, expires_at}: a presigned link into the customer's own bucket
     */
    public function download(string $environment, array $body): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/downloads', $body));
    }

    /**
     * GET /api/environments/{environment}/backups/kit: the Recovery Kit as
     * the runner last wrote it, without a key. Brewless notes the hash as downloaded.
     *
     * @return array<string, mixed> {files{<name>: <content>}, hash, written_at, links[{name, url, sha256}]}
     */
    public function kit(string $environment): array
    {
        return $this->data($this->api->get('/api/environments/'.$environment.'/backups/kit'));
    }

    /**
     * POST /api/environments/{environment}/backups/recovery-keys {public_key}
     * (SPKI, base64; RSA-OAEP 3072, SHA-256).
     *
     * @return array<string, mixed> {id (the request), status: pending, expires_at}
     */
    public function askRecoveryKey(string $environment, string $publicKey): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/recovery-keys', ['public_key' => $publicKey]));
    }

    /**
     * GET /api/environments/{environment}/backups/recovery-keys/{request}
     *
     * @return array<string, mixed> {id, status: pending|ready|failed|expired, ciphertext|null (base64), algorithm, key_ids{<destination>: <restic key id>}, error{code, message}|null}
     */
    public function recoveryKey(string $environment, string $request): array
    {
        return $this->data($this->api->get('/api/environments/'.$environment.'/backups/recovery-keys/'.$request));
    }

    /**
     * POST /api/environments/{environment}/backups/recovery-keys/{request}/confirm {}:
     * the person stored it. Brewless deletes the ciphertext and removes the keys it replaces.
     *
     * @return array<string, mixed> {confirmed_at}
     */
    public function confirmRecoveryKey(string $environment, string $request): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/recovery-keys/'.$request.'/confirm'));
    }

    /**
     * GET /api/backup-destinations: the organisation's destinations, also those of one environment.
     *
     * @return list<array<string, mixed>> [{id, name, kind, role, environment|null (slug), region, endpoint, bucket, prefix,
     *                                    object_lock, lock_mode, status, checked_at, last_error, independence[string]}]
     */
    public function destinations(): array
    {
        return $this->list($this->api->get('/api/backup-destinations'));
    }

    /**
     * POST /api/backup-destinations {name, kind, environment_id|null, endpoint, region, bucket, prefix, path_style, tls_verify, object_lock}.
     * No credential: the answer says where to write them.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> a destination, with secrets[{name, path, region, project_id}]: one per project of the environments that use it
     */
    public function addDestination(array $body): array
    {
        return $this->data($this->api->post('/api/backup-destinations', $body));
    }

    /**
     * POST /api/backup-destinations/{destination}/credentials {secrets[{project_id, region, secret_id, revision}]}:
     * where the credentials are, never the credentials.
     *
     * @param  list<array{project_id: string, region: string, secret_id: string, revision: int}>  $secrets
     * @return array<string, mixed> the destination
     */
    public function storedCredentials(string $destination, array $secrets): array
    {
        return $this->data($this->api->post('/api/backup-destinations/'.$destination.'/credentials', ['secrets' => $secrets]));
    }

    /**
     * POST /api/backup-destinations/{destination}/tests {environment_id|null, key}: the runner's
     * connectivity and capability test, as a job in the customer's account.
     *
     * @return array<string, mixed> {id, status: pending|passed|failed, capabilities{put, get, list, delete, versioning, object_lock, lock_mode, multipart}|null, error{code, message}|null}
     */
    public function testDestination(string $destination, ?string $environment, string $key): array
    {
        return $this->data($this->api->post('/api/backup-destinations/'.$destination.'/tests', ['environment_id' => $environment, 'key' => $key]));
    }

    /**
     * GET /api/backup-destinations/{destination}/tests/{test}
     *
     * @return array<string, mixed> a test, as testDestination() returns it
     */
    public function testOf(string $destination, string $test): array
    {
        return $this->data($this->api->get('/api/backup-destinations/'.$destination.'/tests/'.$test));
    }

    /**
     * GET /api/operations/{operation}: the existing route every operation is followed by.
     *
     * @return array<string, mixed>
     */
    public function operation(string $operation): array
    {
        return $this->data($this->api->get('/api/operations/'.$operation));
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function data(array $answer): array
    {
        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return list<array<string, mixed>>
     */
    private function list(array $answer): array
    {
        return array_values(array_filter(is_array($answer['data'] ?? null) ? $answer['data'] : [], is_array(...)));
    }
}
