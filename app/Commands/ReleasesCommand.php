<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\FollowsReleases;
use App\Commands\Concerns\ShowsLocalTimes;
use App\Commands\Concerns\TalksToBrewless;
use App\Support\Api;
use App\Support\ApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class ReleasesCommand extends Command
{
    use FollowsReleases;
    use ShowsLocalTimes;
    use TalksToBrewless;

    protected $signature = 'releases {environment : The environment whose releases to list}
        {--follow= : Wait for the release of this commit, such as one Deploy on push starts, and follow it until it is live or fails}
        {--wait=900 : With --follow, how many seconds to wait for the release to appear}';

    protected $description = 'List the latest releases of an environment';

    /** Seconds between two looks for a release that is not there yet. */
    private const int LOOK_EVERY = 5;

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();
            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);

            if (is_string($this->option('follow')) && $this->option('follow') !== '') {
                return $this->followCommit($api, $environment, $slug, $this->option('follow'));
            }

            $releases = $api->get('/api/environments/'.$environment['id'].'/releases')['data'] ?? [];

            if ($releases === []) {
                $this->components->info('No releases yet. Run: brewless deploy '.$slug);

                return self::SUCCESS;
            }

            $this->table(['Release', 'Status', 'Commit', 'By', 'Started ('.$this->localZone()->getName().')'], array_map(fn (array $release): array => [
                $release['number'].(($release['source'] ?? '') === 'rollback' ? ' (rollback)' : ''),
                $release['status'],
                substr((string) $release['commit'], 0, 12),
                $release['actor_name'] ?? '',
                $this->localMoment($release['created_at'] ?? null),
            ], $releases));

            $this->underWay($releases, $slug);

            return self::SUCCESS;
        });
    }

    /**
     * A pipeline that pushed a commit learns from this whether the release
     * Deploy on push made of it went live, without starting a second one.
     *
     * @param  array<string, mixed>  $environment
     */
    private function followCommit(Api $api, array $environment, string $slug, string $commit): int
    {
        $commit = strtolower(trim($commit));

        if (preg_match('/^[0-9a-f]{7,40}$/', $commit) !== 1) {
            throw new RuntimeException('--follow takes a commit hash, such as the full hash of the commit that was pushed.');
        }

        $wait = max(0, (int) $this->option('wait'));
        // By the clock, not by counting looks: each look also waits for Brewless to answer (900 became 20 minutes).
        $deadline = Carbon::now()->addSeconds($wait);
        $this->line('  Waiting for the release of commit '.substr($commit, 0, 12).' on '.$slug.'.');

        while (true) {
            try {
                $releases = $api->get('/api/environments/'.$environment['id'].'/releases')['data'] ?? [];
            } catch (ApiException $exception) {
                if (! $this->worthAnotherLook($exception)) {
                    throw $exception;
                }

                $releases = [];
            }

            $release = collect($releases)->first(fn (array $release): bool => str_starts_with(strtolower((string) ($release['commit'] ?? '')), $commit));

            if (is_array($release)) {
                $this->line('  Release '.$release['number'].' ('.$release['status'].')');
                $release = $this->follow($api, $release);

                // Live and already replaced by a newer push: it went live all the same.
                if (($release['status'] ?? '') === 'superseded') {
                    $this->newLine();
                    $this->components->info('Release '.$release['number'].' went live, and a newer release has replaced it since.');

                    return self::SUCCESS;
                }

                return $this->conclude($api, $release, $environment) ? self::SUCCESS : self::FAILURE;
            }

            if (Carbon::now()->addSeconds(self::LOOK_EVERY)->greaterThan($deadline)) {
                break;
            }

            Sleep::for(self::LOOK_EVERY)->seconds();
        }

        $this->components->error('No release of commit '.substr($commit, 0, 12).' appeared on '.$slug.' within '.$wait.' seconds. Deploy on push may have refused it, for a change a push may not make; its page in the console says why.');

        return self::FAILURE;
    }

    /**
     * What the release under way is at, and what it waits for, as Brewless
     * says it: otherwise only the console shows why a release takes long.
     *
     * @param  list<array<string, mixed>>  $releases
     */
    private function underWay(array $releases, string $slug): void
    {
        $release = $this->releaseUnderWay($releases);
        $step = $release === null ? null : $this->runningStep($release);

        if ($release === null || $step === null) {
            return;
        }

        $hint = $step['error_message'] ?? null;

        $this->newLine();
        $this->line('  Release '.$release['number'].' is at: '.$this->stepLabel((string) $step['name'], $release)
            .(is_string($hint) && $hint !== '' ? ' <fg=gray>· '.OutputFormatter::escape($hint).'</>' : ''));
        $this->line('  <fg=gray>Stop it with: brewless cancel '.$slug.'</>');
    }
}
