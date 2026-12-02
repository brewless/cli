<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every call the disaster recovery commands make to Brewless (BL-401):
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
}
