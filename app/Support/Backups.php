<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every call the backup commands make to Brewless, in one place (BL-396,
 * BL-397). These are the console's own backup routes, reached through /cli.
 *
 * Backup data and the recovery key never pass through Brewless: the recovery
 * key comes back encrypted with a key pair made on this machine (see
 * HandoverKeyPair), and a download is a presigned link into the customer's
 * own bucket. The credentials of a destination do pass through it, as from
 * the console: Brewless writes them into the Secret Manager of every
 * environment that backs up and keeps none.
 *
 * Each method names the request and the answer it expects; the answers are
 * the `data` of the api's envelope.
 */
final class Backups
{
    public function __construct(private readonly Api $api) {}

    /** The connection the requests go over, to confirm it is the person on it. */
    public function api(): Api
    {
        return $this->api;
    }

    /**
     * An application's backup switch (BL-396): its own value, and per
     * environment whether backups are on and which layer said so.
     *
     * @return array<string, mixed>
     */
    public function application(string $application): array
    {
        return $this->data($this->api->get('/api/applications/'.$application.'/backups'));
    }

    /**
     * Switch an application's backups: on switches on its production environments only.
     *
     * @return array<string, mixed>
     */
    public function switchApplication(string $application, bool $on): array
    {
        return $this->data($this->api->patch('/api/applications/'.$application.'/backups', ['enabled' => $on]));
    }

    /**
     * GET /api/environments/{environment}/backups: the Backups tab of the console.
     *
     * @return array<string, mixed> {policy{enabled, schedule{kind, at, minute}, timezone, retention{last, hourly, daily, ...}, include_secrets, lock_mode, ...},
     *                              setup{status, failure, last_success_at, overdue_since, ...}, protection{level: protected|partial|setting_up|off, reasons[]},
     *                              estimate{total (cents a month), ...}, recovery_key{confirmed_at, needed, waiting, algorithm (the handover the runner prefers; RSA-OAEP-256 when missing)}, can_back_up,
     *                              items[{id, kind, name, state, reason}], destinations[{id, name, role, kind, region, status, ...}],
     *                              recovery_points[run], history[run], restore_test{enabled, day, max_cost_cents, available},
     *                              restore_tests[test, as test() returns it]}; a run is {id, run_id, job_run_id, kind, trigger, status, started_at,
     *                              finished_at, bytes_read, bytes_added, items (a count), error_code, error_message}
     */
    public function status(string $environment): array
    {
        return $this->data($this->api->get('/api/environments/'.$environment.'/backups'));
    }

    /**
     * POST /api/environments/{environment}/backups/runs: "Back up now".
     *
     * @return array<string, mixed> {job_run_id}: the job's run at Scaleway; the run itself shows in status()'s history once the runner reports
     */
    public function run(string $environment): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/runs'));
    }

    /**
     * POST /api/environments/{environment}/backups/restore-tests {source: cli}: a restore test now (BL-402).
     * Brewless refuses it (422) while a restore or another test of the environment runs, or when restore tests are off.
     *
     * @return array<string, mixed> a test: {id, point, trigger, status: queued|running|verified|partial|failed, status_label, estimate_cents,
     *                              items[{id, kind, name, status: passed|failed|skipped, checks[{name, status, expected, actual, tables[], reason}]}],
     *                              started_at, finished_at, error_code, error_message}; status()'s restore_tests lists them, newest first
     */
    public function test(string $environment): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/restore-tests', ['source' => 'cli']));
    }

    /**
     * POST /api/environments/{environment}/backup-restores
     * {key, type, point (run id), item (item id)|null, paths[], target{region, prefix, same_bucket}, confirm|null}
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> a restore: {id, type, status, point, item{id, name}, paths, target{kind, name, region, prefix, database, bucket, key, new},
     *                              overwrite, confirmation_expires_at, bytes, objects, warnings[{code, message}], download_available, download_expires_at,
     *                              can_switch_over, error_code, error_message, operation{id, status, steps[{name, status}]}}
     */
    public function restore(string $environment, array $body): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backup-restores', $body));
    }

    /**
     * GET /api/backup-restores/{restore}
     *
     * @return array<string, mixed> a restore, as restore() returns it
     */
    public function restoreOf(string $restore): array
    {
        return $this->data($this->api->get('/api/backup-restores/'.$restore));
    }

    /**
     * POST /api/backup-restores/{restore}/confirm {confirm}: the second confirmation of an overwrite.
     *
     * @return array<string, mixed> the restore
     */
    public function confirmRestore(string $restore, string $name): array
    {
        return $this->data($this->api->post('/api/backup-restores/'.$restore.'/confirm', ['confirm' => $name]));
    }

    /**
     * GET /api/backup-restores/{restore}/download, once the restore completed.
     *
     * @return array<string, mixed> {url (https, presigned into the customer's own restore bucket), expires_at}
     */
    public function downloadLink(string $restore): array
    {
        return $this->data($this->api->get('/api/backup-restores/'.$restore.'/download'));
    }

    /**
     * GET /api/environments/{environment}/recovery-kit
     *
     * @return array<string, mixed> {available, hash, downloaded_hash, downloaded_at, changed}
     */
    public function kit(string $environment): array
    {
        return $this->data($this->api->get('/api/environments/'.$environment.'/recovery-kit'));
    }

    /**
     * GET /api/environments/{environment}/recovery-kit/download: the kit as a zip,
     * saved to the file. Brewless notes its hash as downloaded.
     *
     * @return string|null the kit's hash, from X-Recovery-Kit-Hash
     */
    public function downloadKit(string $environment, string $file): ?string
    {
        return $this->api->download('/api/environments/'.$environment.'/recovery-kit/download', $file, 'X-Recovery-Kit-Hash');
    }

    /**
     * POST /api/environments/{environment}/backups/recovery-keys {public_key, algorithm}:
     * an X-Wing public key for HPKE-MLKEM768X25519, or SPKI for RSA-OAEP-256 (3072, SHA-256); base64.
     *
     * @return array<string, mixed> {id (the request), status: pending, expires_at}
     */
    public function askRecoveryKey(string $environment, string $publicKey, string $algorithm): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/recovery-keys', ['public_key' => $publicKey, 'algorithm' => $algorithm]));
    }

    /**
     * POST /api/reauthentication: mail the person signed in a six-digit code
     * to confirm it is them before a destructive backup action (BL-398). The
     * confirmation is bound to this machine's token.
     *
     * @return array<string, mixed> {message, expires_at}
     */
    public function askCode(): array
    {
        return $this->data($this->api->post('/api/reauthentication'));
    }

    /**
     * POST /api/reauthentication/confirm {code}: for the next ten minutes this
     * token may take destructive backup actions. A wrong code is a 422.
     *
     * @return array<string, mixed> {message, valid_until}
     */
    public function confirmCode(string $code): array
    {
        return $this->data($this->api->post('/api/reauthentication/confirm', ['code' => $code]));
    }

    /**
     * GET /api/environments/{environment}/backups/recovery-keys/{request}
     *
     * @return array<string, mixed> {id, status: pending|ready|expired, ciphertext|null (base64), algorithm, expires_at}
     */
    public function recoveryKey(string $environment, string $request): array
    {
        return $this->data($this->api->get('/api/environments/'.$environment.'/backups/recovery-keys/'.$request));
    }

    /**
     * POST /api/environments/{environment}/backups/recovery-keys/{request}/confirm:
     * the person stored it. Brewless forgets the ciphertext and removes the keys it replaces.
     *
     * @return array<string, mixed> {confirmed_at}
     */
    public function confirmRecoveryKey(string $environment, string $request): array
    {
        return $this->data($this->api->post('/api/environments/'.$environment.'/backups/recovery-keys/'.$request.'/confirm'));
    }

    /**
     * GET /api/backups: the organisation's backup page; its destinations are the
     * secondaries every environment can use.
     *
     * @return list<array<string, mixed>> [{id, name, kind, role, region, endpoint, bucket, prefix, path_style, tls_verify,
     *                                    object_lock, lock_mode, lock_days, capabilities{...}, status: untested|testing|ok|failed, checked_at, last_error}]
     */
    public function destinations(): array
    {
        $data = $this->data($this->api->get('/api/backups'));

        return array_values(array_filter(is_array($data['destinations'] ?? null) ? $data['destinations'] : [], is_array(...)));
    }

    /**
     * POST /api/backups/destinations {name, kind, endpoint, region, bucket, prefix, path_style, tls_verify, object_lock, access_key, secret_key}.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed> the destination
     */
    public function addDestination(array $body): array
    {
        return $this->data($this->api->post('/api/backups/destinations', $body));
    }

    /**
     * POST /api/backups/destinations/{destination}/test: the runner's capability test,
     * as a job in the customer's account. The outcome lands on the destination.
     *
     * @return array<string, mixed> {request, destination}
     */
    public function testDestination(string $destination): array
    {
        return $this->data($this->api->post('/api/backups/destinations/'.$destination.'/test'));
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function data(array $answer): array
    {
        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }
}
