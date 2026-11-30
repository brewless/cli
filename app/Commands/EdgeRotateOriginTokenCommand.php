<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToBrewless;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use LaravelZero\Framework\Commands\Command;

use function in_array;
use function is_array;
use function is_string;

final class EdgeRotateOriginTokenCommand extends Command
{
    use TalksToBrewless;

    /** What each step says once it is done. */
    private const array STEPS = [
        'mint' => 'New token made in your Secret Manager',
        'check' => 'Your web container lets the new token in',
        'edge' => 'The edge sends the new token',
        'retire' => 'The token before it deleted',
    ];

    protected $signature = 'edge:rotate-origin-token {environment : The environment whose origin token to replace}
        {--force : Do not ask for confirmation}';

    protected $description = 'Replace the token with which the edge is let in to a private web container';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();
            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);

            $this->newLine();
            $this->line('  Replacing the origin token of <options=bold>'.$project->application.'</> on <options=bold>'.$slug.'</>.');
            $this->line('  With that token Scaleway lets the edge in to your private web container (edge.private_origin).');
            $this->line('  The new token is tried on the container before the edge sends it, and the old one is');
            $this->line('  deleted only after, so your site keeps answering. No release is needed.');

            if (! $this->option('force') && ! $this->confirm('Replace the origin token of '.$slug.'?')) {
                return self::SUCCESS;
            }

            $operation = $api->post('/api/environments/'.$environment['id'].'/edge/origin-token', ['key' => 'cli-'.Str::lower(Str::random(24))])['data'] ?? [];
            $printed = [];

            while (true) {
                foreach ($operation['steps'] ?? [] as $step) {
                    $name = (string) ($step['name'] ?? '');

                    if (($step['status'] ?? '') === 'succeeded' && ! isset($printed[$name])) {
                        $printed[$name] = true;
                        $this->line('  <fg=green>✓</> '.(self::STEPS[$name] ?? $name));
                    }
                }

                if (in_array($operation['status'] ?? '', ['succeeded', 'failed', 'cancelled'], true)) {
                    break;
                }

                Sleep::for(5)->seconds();

                $operation = $api->get('/api/operations/'.$operation['id'])['data'] ?? $operation;
            }

            if (($operation['status'] ?? '') !== 'succeeded') {
                $this->newLine();
                $this->components->error(is_string($operation['error_message'] ?? null) ? $operation['error_message'] : 'The token was not replaced.');

                return self::FAILURE;
            }

            $result = is_array($operation['result'] ?? null) ? $operation['result'] : [];

            $this->newLine();
            $this->components->info('The origin token of '.$slug.' is replaced'.($result['revision'] ?? null ? ' (version '.$result['revision'].' in your Secret Manager)' : '').'.');

            return self::SUCCESS;
        });
    }
}
