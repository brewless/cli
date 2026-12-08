<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToBrewless;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use LaravelZero\Framework\Commands\Command;

final class DomainRemoveCommand extends Command
{
    use TalksToBrewless;

    protected $signature = 'domain:remove {environment : The environment that answers on the domain now}
        {hostname : The domain, such as shop.example.eu}
        {--force : Remove without asking first}';

    protected $description = 'Take a domain of your own off an environment; its DNS record is left alone';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();
            $api = $this->api($project->organisation);
            ['environment' => $environment] = $this->environment($api, $project, (string) $this->argument('environment'));
            $hostname = strtolower(trim((string) $this->argument('hostname')));
            $question = 'Take '.$hostname.' off '.$this->argument('environment').'? Visitors of '.$hostname.' then no longer reach it.';

            // Without a terminal to ask in, a missing --force is a mistake, not a no.
            if (! $this->option('force') && ! $this->input->isInteractive()) {
                $this->components->error('Pass --force to take '.$hostname.' off without being asked.');

                return self::FAILURE;
            }

            if (! $this->option('force') && ! $this->confirm($question)) {
                $this->components->info('Nothing was removed.');

                return self::SUCCESS;
            }

            $operation = $api->post('/api/environments/'.$environment['id'].'/domains/remove', [
                'hostname' => $hostname,
                'key' => 'cli-'.Str::lower(Str::random(24)),
            ])['data'] ?? [];

            while (! in_array($operation['status'] ?? '', ['succeeded', 'failed', 'cancelled'], true)) {
                Sleep::for(2)->seconds();

                $operation = $api->get('/api/operations/'.$operation['id'])['data'] ?? $operation;
            }

            if (($operation['status'] ?? '') !== 'succeeded') {
                $this->components->error($operation['error_message'] ?? $hostname.' was not taken off.');

                return self::FAILURE;
            }

            $this->components->info($hostname.' is no longer a domain of '.$this->argument('environment').'.');
            $this->notices(is_array($operation['result'] ?? null) ? $operation['result'] : []);

            return self::SUCCESS;
        });
    }
}
