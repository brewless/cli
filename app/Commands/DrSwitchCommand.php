<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\Api;
use App\Support\DisasterRecovery;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use LaravelZero\Framework\Commands\Command;

use function implode;
use function in_array;
use function is_array;
use function is_string;

/**
 * Switch the domains of an environment to its rebuild in another region
 * (BL-549): the edge in front of the old environment, with every domain on
 * it, sends its visitors to the rebuild. The DNS records stay as they are;
 * the old environment keeps running with an edge address of its own, and
 * nothing is removed. An approval of its own: the rebuilt environment is
 * named again. With --check, Brewless asks its home page once first.
 */
final class DrSwitchCommand extends Command
{
    use ManagesBackups;

    /** What each step of the switch says once it is done. */
    private const array STEPS = [
        'check' => 'The rebuild answered',
        'hand' => 'The spare edge handed to the old environment',
        'move' => 'The edge with the domains points at the rebuild',
        'records' => 'Domains, certificates and DNS zone moved in Brewless',
        'release' => 'The live release put live again on the moved edge',
        'finish' => 'Recorded in the audit trail',
    ];

    protected $signature = 'dr:switch
        {environment : The rebuilt environment, such as production-nl-ams}
        {--check : Ask the rebuild\'s home page once first, and only switch when it answers without a server error}
        {--no-wait : Start the switch and do not follow it}
        {--force : Do not ask for the name of the environment}';

    protected $description = 'Switch the domains of an environment to its rebuild in another region';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();
            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);
            $recovery = new DisasterRecovery($api);
            $status = $recovery->status((string) $environment['id']);
            $rebuilt = is_array($status['rebuilt'] ?? null) ? $status['rebuilt'] : [];

            if ($status === null || ($rebuilt['slug'] ?? null) !== $slug) {
                $this->components->error($slug.' is not a rebuild of another environment. Name the rebuilt environment, such as production-nl-ams.');

                return self::FAILURE;
            }

            $source = is_array($status['source'] ?? null) ? $status['source'] : [];
            $domains = array_filter(is_array($status['domains'] ?? null) ? $status['domains'] : [], is_string(...));
            $left = array_filter(is_array($status['domains_left'] ?? null) ? $status['domains_left'] : [], is_string(...));

            $this->newLine();
            $this->line('  The edge in front of <options=bold>'.($source['slug'] ?? '?').'</> will send its visitors to <options=bold>'.$slug.'</> in '.($rebuilt['region'] ?? '?').'.');
            $this->line('  Domains that move: '.($domains === [] ? 'none yet, only the edge address' : implode(', ', $domains)).'.');
            $this->line('  The DNS records stay as they are. '.($source['slug'] ?? '').' keeps running with an edge address of its own; nothing is removed.');

            if ($left !== []) {
                $this->components->warn(implode(', ', $left).' point at the container of '.($source['slug'] ?? '').' itself and stay with it: change their DNS yourself.');
            }

            $this->line($this->option('check') ? '  First Brewless asks the home page of '.$slug.' once.' : '  Without --check, Brewless does not ask '.$slug.' anything first.');

            if (! $this->option('force') && $this->ask('Type '.$slug.' to switch the domains to it') !== $slug) {
                $this->components->warn('Nothing was switched.');

                return self::SUCCESS;
            }

            $operation = $this->confirmingItIsYouWith($api, fn (): array => $recovery->switch((string) $environment['id'], $slug, (bool) $this->option('check'), 'cli-'.Str::lower(Str::random(24))));

            if ($this->option('no-wait')) {
                $this->components->info('The switch was started. Follow it with brewless dr:status '.$slug.'.');

                return self::SUCCESS;
            }

            $operation = $this->follow($api, $operation);

            if (($operation['status'] ?? '') !== 'succeeded') {
                $this->newLine();
                $this->components->error(is_string($operation['error_message'] ?? null) ? $operation['error_message'] : 'The switch did not finish.');

                return self::FAILURE;
            }

            $this->newLine();
            $this->components->info('The domains lead to '.$slug.'.');

            return self::SUCCESS;
        });
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private function follow(Api $api, array $operation): array
    {
        $printed = [];

        while (true) {
            foreach ($this->listOf($operation['steps'] ?? null) as $step) {
                $name = (string) ($step['name'] ?? '');

                if (($step['status'] ?? '') === 'succeeded' && ($step['skipped'] ?? false) !== true && ! isset($printed[$name])) {
                    $printed[$name] = true;
                    $this->line('  <fg=green>✓</> '.(self::STEPS[$name] ?? $name));
                }
            }

            if (in_array($operation['status'] ?? '', ['succeeded', 'failed', 'cancelled'], true)) {
                return $operation;
            }

            Sleep::for(5)->seconds();

            $operation = $api->get('/api/operations/'.$operation['id'])['data'] ?? $operation;
        }
    }
}
