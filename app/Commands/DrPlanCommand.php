<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\ApiException;
use App\Support\DisasterRecovery;
use LaravelZero\Framework\Commands\Command;

final class DrPlanCommand extends Command
{
    use ManagesBackups;

    private const array REGIONS = ['fr-par', 'nl-ams', 'pl-waw', 'it-mil'];

    /** How Brewless names a plan it does not offer yet (the feature is behind a flag). */
    private const string DISABLED = 'disaster_recovery_disabled';

    /** What leaves nothing to rebuild; every other point of `cannot` is a warning. */
    private const array BLOCKERS = ['same_region', 'no_point'];

    private const array ACTIONS = [
        'same' => 'made again',
        'substitute' => '<fg=yellow>replaced</>',
        'keep' => 'stays',
        'skip' => '<fg=yellow>not rebuilt</>',
        'unavailable' => '<fg=red>cannot be made</>',
    ];

    protected $signature = 'dr:plan
        {environment : The environment to rebuild}
        {--region= : The region to rebuild it in: fr-par, nl-ams, pl-waw or it-mil}
        {--json : Print the plan as JSON}';

    protected $description = 'Show what rebuilding an environment in another region from its backups would take. Changes nothing';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $region = (string) $this->option('region');

            if (! in_array($region, self::REGIONS, true)) {
                $this->components->error('Name the region to rebuild in with --region: '.implode(', ', self::REGIONS).'.');

                return self::FAILURE;
            }

            $project = $this->project();
            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);
            try {
                $plan = new DisasterRecovery($api)->plan((string) $environment['id'], $region);
            } catch (ApiException $exception) {
                if ($exception->status === 404 && $exception->error === self::DISABLED) {
                    $this->components->error('Disaster recovery is not switched on in Brewless yet.');

                    return self::FAILURE;
                }

                throw $exception;
            }

            $blocked = array_intersect(array_column($this->listOf($plan['cannot'] ?? null), 'key'), self::BLOCKERS) !== [];

            if ($this->option('json') === true) {
                $this->line((string) json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return $blocked ? self::FAILURE : self::SUCCESS;
            }

            $this->newLine();
            $this->line('  Rebuilding <options=bold>'.$slug.'</> from '.($plan['source_region'] ?? '?').' in <options=bold>'.$region.'</>. Nothing is changed by this command.');
            $this->newLine();

            $point = is_array($plan['point'] ?? null) ? $plan['point'] : null;
            $this->components->twoColumnDetail('Recovery point', $point === null ? '<fg=red>none</>' : 'run:'.($point['run_id'] ?? '?').', '.$this->localMoment($point['at'] ?? null));

            if ($point !== null) {
                $this->components->twoColumnDetail('From', ($point['destination']['name'] ?? '?').' ('.($point['destination']['region'] ?? '?').')');
                $this->components->twoColumnDetail('Release', is_string($point['git_sha'] ?? null) ? $point['git_sha'] : 'unknown');
                $this->components->twoColumnDetail('Stored source', ($point['build_context'] ?? false) === true ? '<fg=green>yes</>, the rebuild does not need the Git provider' : '<fg=yellow>no</>');
            }

            if (is_int($plan['data_bytes'] ?? null)) {
                $this->components->twoColumnDetail('Data to restore', number_format($plan['data_bytes'] / 1_000_000_000, 1).' GB');
            }

            $estimate = is_array($plan['estimate'] ?? null) ? $plan['estimate'] : [];

            if (is_int($estimate['monthly_cents'] ?? null)) {
                $this->components->twoColumnDetail('Estimate', 'about €'.number_format($estimate['monthly_cents'] / 100, 2).' a month at list prices of '.($estimate['prices_checked_at'] ?? '?').', paid to your provider');
            }

            $resources = $this->listOf($plan['resources'] ?? null);

            if ($resources !== []) {
                $this->newLine();
                $this->table(['Resource', 'Now', 'In '.$region, '', 'Note'], array_map(static fn (array $resource): array => [
                    $resource['name'] ?? '',
                    $resource['from']['kind'] ?? '',
                    is_array($resource['to'] ?? null) ? trim(($resource['to']['kind'] ?? '').' '.($resource['to']['size'] ?? '')) : '',
                    self::ACTIONS[$resource['action'] ?? ''] ?? ($resource['action'] ?? ''),
                    is_string($resource['note_text'] ?? null) ? $resource['note_text'] : '',
                ], $resources));
            }

            $steps = $this->listOf($plan['steps'] ?? null);

            if ($steps !== []) {
                $this->line('  Steps:');

                foreach ($steps as $index => $step) {
                    $this->line('  '.($index + 1).'. '.($step['label'] ?? $step['key'] ?? '').(($step['approval'] ?? false) === true ? ' <fg=yellow>(asks you first)</>' : ''));
                }
            }

            $cannot = $this->listOf($plan['cannot'] ?? null);

            foreach ($cannot as $item) {
                $this->components->warn(is_string($item['message'] ?? null) ? $item['message'] : (string) ($item['key'] ?? ''));
            }

            return $blocked ? self::FAILURE : self::SUCCESS;
        });
    }
}
