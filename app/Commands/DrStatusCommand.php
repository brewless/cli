<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ManagesBackups;
use App\Support\ApiException;
use App\Support\DisasterRecovery;
use LaravelZero\Framework\Commands\Command;

use function implode;
use function is_array;
use function is_string;
use function json_encode;

/**
 * How the latest rebuild of an environment stands (BL-549): asked of the
 * old environment or of its rebuild. What its first release still needs
 * (variable names only), whether a release of it is live, and whether the
 * domains are switched to it. Changes nothing.
 */
final class DrStatusCommand extends Command
{
    use ManagesBackups;

    protected $signature = 'dr:status
        {environment : The environment that was rebuilt, or its rebuild}
        {--json : Print the answer as JSON}';

    protected $description = 'Show how the latest rebuild of an environment in another region stands';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();
            $api = $this->api($project->organisation);
            ['environment' => $environment] = $this->environment($api, $project, (string) $this->argument('environment'));

            try {
                $status = new DisasterRecovery($api)->status((string) $environment['id']);
            } catch (ApiException $exception) {
                if ($exception->status === 404 && $exception->error === 'disaster_recovery_disabled') {
                    $this->components->error('Disaster recovery is not switched on in Brewless yet.');

                    return self::FAILURE;
                }

                throw $exception;
            }

            if ($this->option('json')) {
                $this->line((string) json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            if ($status === null) {
                $this->components->info('This environment was never rebuilt in another region, and is no rebuild.');

                return self::SUCCESS;
            }

            $source = is_array($status['source'] ?? null) ? $status['source'] : [];
            $rebuilt = is_array($status['rebuilt'] ?? null) ? $status['rebuilt'] : [];
            $rebuild = is_array($status['rebuild'] ?? null) ? $status['rebuild'] : [];
            $release = is_array($status['release'] ?? null) ? $status['release'] : null;
            $target = (string) ($rebuilt['slug'] ?? '');
            $missing = array_values(array_filter(is_array($status['variables_missing'] ?? null) ? $status['variables_missing'] : [], is_string(...)));

            $this->newLine();
            $this->line('  <options=bold>'.($source['slug'] ?? '?').'</> ('.($source['region'] ?? '?').') was rebuilt as <options=bold>'.$target.'</> ('.($rebuilt['region'] ?? '?').').');
            $this->line('  Rebuild: '.($rebuild['status'] ?? '?').(is_string($rebuild['error_message'] ?? null) ? ' — '.$rebuild['error_message'] : '').'.');
            $this->line('  Release: '.($release === null ? 'none yet' : $release['number'].' ('.$release['status'].')').'.');

            if ($missing !== []) {
                $this->components->warn('Variables '.($source['slug'] ?? '').' had that '.$target.' does not have yet: '.implode(', ', $missing).'.');
                $this->line('  Set them with brewless env:push '.$target.', then run brewless dr:deploy '.$target.'.');
            } elseif (($status['live'] ?? false) !== true && ($rebuild['status'] ?? null) === 'succeeded') {
                $this->line('  Nothing is live yet: run brewless dr:deploy '.$target.'.');
            }

            $domains = array_filter(is_array($status['domains'] ?? null) ? $status['domains'] : [], is_string(...));
            $left = array_filter(is_array($status['domains_left'] ?? null) ? $status['domains_left'] : [], is_string(...));

            if (($status['switched'] ?? false) === true) {
                $this->components->info('The domains lead to '.$target.($domains === [] ? '.' : ': '.implode(', ', $domains).'.'));
            } elseif (($status['can_switch'] ?? false) === true) {
                $this->line('  The domains still lead to '.($source['slug'] ?? '').($domains === [] ? '' : ' ('.implode(', ', $domains).')').'. Switch them with brewless dr:switch '.$target.'.');
            } elseif (($status['edge'] ?? false) !== true) {
                $this->line('  The domains can only be switched with an edge at bunny.net in front of both environments.');
            }

            if ($left !== []) {
                $this->components->warn(implode(', ', $left).' point at the container of '.($source['slug'] ?? '').' itself and stay with it: change their DNS yourself.');
            }

            $switch = is_array($status['switch'] ?? null) ? $status['switch'] : null;

            if ($switch !== null && ($switch['status'] ?? null) === 'failed') {
                $this->components->warn('The last switch failed: '.($switch['error_message'] ?? 'see the console.'));
            }

            $this->newLine();

            return self::SUCCESS;
        });
    }
}
