<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\FindsBackupDestinations;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

final class BackupDestinationTestCommand extends Command
{
    use FindsBackupDestinations;

    private const array CAPABILITIES = [
        'put' => 'Write',
        'get' => 'Read',
        'list' => 'List',
        'delete' => 'Delete',
        'multipart' => 'Multipart uploads',
        'versioning' => 'Versioning',
        'object_lock' => 'Object Lock',
    ];

    protected $signature = 'backup:destination:test {name : The destination to test}';

    protected $description = 'Test a backup destination from your own account: write, read, list, delete, versioning and Object Lock';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $backups = $this->destinationsApi();
            $name = (string) $this->argument('name');
            $destination = $this->destinationNamed($backups, $name);

            $this->line('  The runner in your Scaleway project tests '.$name.' on a test prefix, with the credentials in your Secret Manager.');

            $destination = $backups->testDestination((string) $destination['id'])['destination'] ?? $destination;

            // The outcome lands on the destination once the runner reports it.
            while (! is_array($destination) || ($destination['status'] ?? 'testing') === 'testing') {
                Sleep::for(5)->seconds();

                $destination = $this->destinationNamed($backups, $name);
            }

            $capabilities = is_array($destination['capabilities'] ?? null) ? $destination['capabilities'] : [];

            foreach (self::CAPABILITIES as $key => $label) {
                if (array_key_exists($key, $capabilities)) {
                    $this->line('  '.($capabilities[$key] === true ? '<fg=green>✓</>' : '<fg=red>✗</>').' '.$label.($key === 'object_lock' && is_string($capabilities['lock_mode'] ?? null) ? ' ('.$capabilities['lock_mode'].')' : ''));
                }
            }

            if (($destination['status'] ?? '') !== 'ok') {
                throw new RuntimeException(is_string($destination['last_error'] ?? null) && $destination['last_error'] !== '' ? $name.' did not pass: '.$destination['last_error'] : $name.' did not pass the test.');
            }

            $this->components->info($name.' works.'.(($capabilities['object_lock'] ?? false) === true ? '' : ' It has no Object Lock: whoever holds its key can delete the backups in it.'));

            return self::SUCCESS;
        });
    }
}
