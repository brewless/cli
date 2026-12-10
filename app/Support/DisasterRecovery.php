<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every call the disaster recovery commands make to Brewless (BL-401, BL-446):
 * rebuilding an environment in another region from its backups. The data
 * itself never passes through Brewless: restores run in the customer's own
 * account, from the customer's own repositories.
 */
final class DisasterRecovery
{
    public function __construct(private readonly Api $api) {}

    /**
     * GET /api/environments/{environment}/disaster-recovery/plan?region=: what a rebuild would take. Changes nothing.
     *
     * @return array<string, mixed> {environment{id, name, application}, source_region, target_region,
     *                              point{run_id, at, destination{id, name, region}, git_sha, build_context, pinned, status}|null, points[point],
     *                              resources[{kind, name, from{kind, region}, to{kind, region, size}|null, action: same|substitute|keep|skip|unavailable, note, note_text}],
     *                              steps[{key, label, approval}], cannot[{key, message}],
     *                              estimate{monthly_cents, currency, lines[{name, kind, cents|null}], estimate, prices_checked_at}, data_bytes}
     */
    public function plan(string $environment, string $region): array
    {
        $answer = $this->api->get('/api/environments/'.$environment.'/disaster-recovery/plan', ['region' => $region]);

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /**
     * POST /api/environments/{environment}/disaster-recovery/run (BL-446):
     * rebuild the environment in another region as a new environment
     * `<env>-<region>` next to it. The same key starts one rebuild.
     *
     * @return array<string, mixed> the operation `dr.rebuild`: {id, kind, status, steps[{name, status, error_message}], result, error_message}
     */
    public function run(string $environment, string $region, ?string $point, string $key): array
    {
        $answer = $this->api->post('/api/environments/'.$environment.'/disaster-recovery/run', array_filter(['region' => $region, 'point' => $point, 'key' => $key], static fn (?string $value): bool => $value !== null));

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }
}
