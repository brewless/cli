<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\DisasterRecovery;
use Illuminate\Support\Str;
use LaravelZero\Framework\Commands\Command;

use function is_array;
use function is_int;

/**
 * The first release of a rebuilt environment once its variables are there
 * (BL-549): the commit of the recovery point, built from the source in the
 * backup when it holds one. Brewless refuses while variables are missing.
 */
final class DrDeployCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'dr:deploy
        {environment : The rebuilt environment, such as production-nl-ams}';

    protected $description = 'Deploy a rebuilt environment once its variables are there';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();
            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);

            $operation = new DisasterRecovery($api)->deploy((string) $environment['id'], 'cli-'.Str::lower(Str::random(24)));
            $result = is_array($operation['result'] ?? null) ? $operation['result'] : [];

            $this->components->info('The release of '.$slug.' was started'.(is_int($result['release'] ?? null) ? ' (release '.$result['release'].')' : '').'. Follow it with brewless releases '.$slug.'; then switch the domains with brewless dr:switch '.$slug.'.');

            return self::SUCCESS;
        });
    }
}
