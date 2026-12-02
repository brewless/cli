<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Support\Backups;
use RuntimeException;

/**
 * The organisation's backup destinations, named by their name on the command line.
 */
trait FindsBackupDestinations
{
    use TalksToBrewless;

    protected function destinationsApi(): Backups
    {
        return new Backups($this->api($this->project()->organisation));
    }

    /**
     * @return array<string, mixed>
     */
    protected function destinationNamed(Backups $backups, string $name): array
    {
        foreach ($backups->destinations() as $destination) {
            if (($destination['name'] ?? null) === $name) {
                return $destination;
            }
        }

        throw new RuntimeException('There is no backup destination "'.$name.'". See them with: brewless backup:destination:list');
    }
}
