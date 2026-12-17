<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\Api;
use App\Support\ApiException;
use App\Support\DisasterRecovery;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use LaravelZero\Framework\Commands\Command;

use function in_array;
use function is_array;
use function is_int;
use function is_string;

/**
 * Rebuild an environment in another region from its backups (BL-446): a
 * new environment `<env>-<region>` next to the old one, set up in your own
 * Scaleway account and filled from the recovery point. The old environment,
 * its domains and the CDN stay as they are: pointing them at the new one is
 * a step of its own, and not doing it is the way back.
 */
final class DrRunCommand extends Command
{
    use ManagesBackups;

    private const array REGIONS = ['fr-par', 'nl-ams', 'pl-waw', 'it-mil'];

    private const string DISABLED = 'disaster_recovery_disabled';

    /** What leaves nothing to rebuild from. */
    private const array BLOCKERS = ['same_region', 'no_point', 'point_in_lost_region'];

    /** What each step of the rebuild says once it is done. */
    private const array STEPS = [
        'provision' => 'Environment set up in the target region',
        'backups' => 'Backups of the new environment set up',
        'access' => 'The old backups opened for the new environment',
        'restore' => 'Databases and buckets put back',
        'source' => 'Source of the release in place',
        'deploy' => 'Release of the recovery point',
        'finish' => 'Access to the old backups taken back',
    ];

    protected $signature = 'dr:run
        {environment : The environment to rebuild}
        {--region= : The region to rebuild it in: fr-par, nl-ams, pl-waw or it-mil}
        {--point= : The run id of the recovery point to start from; the plan\'s own choice without it}
        {--no-wait : Start the rebuild and do not follow it}
        {--force : Do not ask for confirmation}';

    protected $description = 'Rebuild an environment in another region from its backups, as a new environment next to it';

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
            $recovery = new DisasterRecovery($api);

            try {
                $plan = $recovery->plan((string) $environment['id'], $region);
            } catch (ApiException $exception) {
                if ($exception->status === 404 && $exception->error === self::DISABLED) {
                    $this->components->error('Disaster recovery is not switched on in Brewless yet.');

                    return self::FAILURE;
                }

                throw $exception;
            }

            foreach ($this->listOf($plan['cannot'] ?? null) as $cannot) {
                if (in_array($cannot['key'] ?? null, self::BLOCKERS, true)) {
                    $this->components->error(is_string($cannot['message'] ?? null) ? $cannot['message'] : 'There is nothing to rebuild from.');

                    return self::FAILURE;
                }
            }

            $point = is_array($plan['point'] ?? null) ? $plan['point'] : [];
            $estimate = is_array($plan['estimate'] ?? null) ? $plan['estimate'] : [];
            $target = $slug.'-'.$region;

            $this->newLine();
            $this->line('  Rebuilding <options=bold>'.$slug.'</> in <options=bold>'.$region.'</> as a new environment, <options=bold>'.$target.'</>.');
            $this->line('  From recovery point run:'.($this->option('point') ?: ($point['run_id'] ?? '?')).', '.$this->localMoment($point['at'] ?? null).'.');
            $this->line('  Brewless makes its database, bucket, containers and backups in your Scaleway project and puts the data back.');

            if (is_int($estimate['monthly_cents'] ?? null)) {
                $this->line('  That costs about €'.number_format($estimate['monthly_cents'] / 100, 2).' a month at list prices, paid to Scaleway, until you remove it.');
            }

            $this->line('  '.$slug.', its domains and the CDN stay as they are. Pointing them at '.$target.' is a step of its own: brewless dr:switch '.$target.'.');

            foreach ($this->listOf($plan['cannot'] ?? null) as $cannot) {
                $this->components->warn(is_string($cannot['message'] ?? null) ? $cannot['message'] : (string) ($cannot['key'] ?? ''));
            }

            if (! $this->option('force') && ! $this->confirm('Rebuild '.$slug.' in '.$region.'?')) {
                return self::SUCCESS;
            }

            $operation = $recovery->run((string) $environment['id'], $region, is_string($this->option('point')) && $this->option('point') !== '' ? $this->option('point') : null, 'cli-'.Str::lower(Str::random(24)));

            if ($this->option('no-wait')) {
                $this->components->info('The rebuild was started. Follow it on the page of '.$target.' in the console.');

                return self::SUCCESS;
            }

            $operation = $this->follow($api, $operation);

            if (($operation['status'] ?? '') !== 'succeeded') {
                $this->newLine();
                $this->components->error(is_string($operation['error_message'] ?? null) ? $operation['error_message'] : 'The rebuild did not finish.');

                return self::FAILURE;
            }

            $result = is_array($operation['result'] ?? null) ? $operation['result'] : [];
            $this->newLine();

            if (is_int($result['release'] ?? null)) {
                $this->components->info($target.' runs release '.$result['release'].' with the data of the recovery point.');
            } else {
                $this->components->warn('The data is back in '.$target.', but nothing was deployed: '.match ($result['deploy_skipped'] ?? null) {
                    'no_source' => 'the recovery point holds no source. Deploy the commit to '.$target.' from your checkout.',
                    'variables' => $slug.' had variables '.$target.' does not have yet: '.implode(', ', array_filter(is_array($result['variables_missing'] ?? null) ? $result['variables_missing'] : [], is_string(...))).'. Set them with brewless env:push '.$target.', then run brewless dr:deploy '.$target.'.',
                    default => is_string($result['deploy_skipped'] ?? null) ? $result['deploy_skipped'] : 'see the console.',
                });
            }

            return self::SUCCESS;
        });
    }

    /**
     * Follow the rebuild, saying each step once it is done. It takes as
     * long as the restores take; stopping to follow it stops nothing.
     *
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private function follow(Api $api, array $operation): array
    {
        $printed = [];

        while (true) {
            foreach ($this->listOf($operation['steps'] ?? null) as $step) {
                $name = (string) ($step['name'] ?? '');

                if (($step['status'] ?? '') === 'succeeded' && ! isset($printed[$name])) {
                    $printed[$name] = true;
                    $this->line('  <fg=green>✓</> '.(self::STEPS[$name] ?? $name));
                }
            }

            if (in_array($operation['status'] ?? '', ['succeeded', 'failed', 'cancelled'], true)) {
                return $operation;
            }

            Sleep::for(15)->seconds();

            $operation = $api->get('/api/operations/'.$operation['id'])['data'] ?? $operation;
        }
    }
}
