<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every call the disaster recovery commands make to Brewless (BL-401, BL-446, BL-549):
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

    /**
     * GET /api/environments/{environment}/disaster-recovery (BL-549): how the
     * latest rebuild stands, asked of the old environment or of its rebuild.
     * Variable names only, never a value.
     *
     * @return array<string, mixed>|null {rebuild{operation}, source{id, slug, name, region}, rebuilt{id, slug, name, region},
     *                                   git_sha, build_context, deploy_skipped, variables_missing[string], release{number, status}|null,
     *                                   live, switch{operation}|null, switched, can_switch, edge, domains[string], domains_left[string]}
     */
    public function status(string $environment): ?array
    {
        $answer = $this->api->get('/api/environments/'.$environment.'/disaster-recovery');

        return is_array($answer['data'] ?? null) ? $answer['data'] : null;
    }

    /**
     * POST /api/environments/{rebuilt}/disaster-recovery/deploy (BL-549): the
     * first release of a rebuild, the commit of its recovery point. The
     * same key starts one release.
     *
     * @return array<string, mixed> the operation of the release
     */
    public function deploy(string $rebuilt, string $key): array
    {
        $answer = $this->api->post('/api/environments/'.$rebuilt.'/disaster-recovery/deploy', ['key' => $key]);

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    /**
     * POST /api/environments/{rebuilt}/disaster-recovery/switch (BL-549):
     * switch the domains of the old environment to its rebuild. `confirm`
     * is the rebuilt environment's slug; `check` asks its home page once
     * first. The same key starts one switch.
     *
     * @return array<string, mixed> the operation `dr.switch`
     */
    public function switch(string $rebuilt, string $confirm, bool $check, string $key): array
    {
        $answer = $this->api->post('/api/environments/'.$rebuilt.'/disaster-recovery/switch', ['confirm' => $confirm, 'check' => $check, 'key' => $key]);

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }
}
