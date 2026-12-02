<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Support\Backups;
use RuntimeException;

/**
 * Destinations belong to the organisation, or to one environment of it, and
 * are named by their name on the command line.
 */
trait FindsBackupDestinations
{
    use TalksToBrewless;

    protected function destinationsApi(): Backups
    {
        return new Backups($this->api($this->project()->organisation));
    }

    /**
     * The id of an environment of this project by its slug, or null for none.
     */
    protected function environmentId(mixed $slug): ?string
    {
        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $project = $this->project();

        return (string) $this->environment($this->api($project->organisation), $project, $slug)['environment']['id'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function destinationNamed(Backups $backups, string $name, mixed $environment): array
    {
        $matches = array_values(array_filter($backups->destinations(), static fn (array $destination): bool => ($destination['name'] ?? null) === $name
            && (! is_string($environment) || $environment === '' || ($destination['environment'] ?? null) === $environment || ($destination['environment'] ?? null) === null)));

        if ($matches === []) {
            throw new RuntimeException('There is no backup destination "'.$name.'". See them with: brewless backup:destination:list');
        }

        if (count($matches) > 1) {
            throw new RuntimeException('More than one backup destination is called "'.$name.'". Say which environment with --environment.');
        }

        return $matches[0];
    }
}
