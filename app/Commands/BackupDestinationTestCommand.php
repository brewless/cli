<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\FindsBackupDestinations;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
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

    protected $signature = 'backup:destination:test {name : The destination to test}
        {--environment= : The environment whose runner tests it; needed when the name is used more than once}';

    protected $description = 'Test a backup destination from your own account: write, read, list, delete, versioning and Object Lock';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $backups = $this->destinationsApi();
            $destination = $this->destinationNamed($backups, (string) $this->argument('name'), $this->option('environment'));

            $this->line('  The runner in your Scaleway project tests '.$destination['name'].' on a test prefix, with the credentials in your Secret Manager.');

            $test = $backups->testDestination((string) $destination['id'], $this->environmentId($this->option('environment')), 'cli-'.Str::lower(Str::random(24)));

            while (($test['status'] ?? 'pending') === 'pending') {
                Sleep::for(5)->seconds();

                $test = $backups->testOf((string) $destination['id'], (string) $test['id']) ?: $test;
            }

            $capabilities = is_array($test['capabilities'] ?? null) ? $test['capabilities'] : [];

            foreach (self::CAPABILITIES as $key => $label) {
                if (array_key_exists($key, $capabilities)) {
                    $this->line('  '.($capabilities[$key] === true ? '<fg=green>✓</>' : '<fg=red>✗</>').' '.$label.($key === 'object_lock' && is_string($capabilities['lock_mode'] ?? null) ? ' ('.$capabilities['lock_mode'].')' : ''));
                }
            }

            if (($test['status'] ?? '') !== 'passed') {
                throw new RuntimeException(is_string($test['error']['message'] ?? null) ? $destination['name'].' did not pass: '.$test['error']['message'] : $destination['name'].' did not pass the test.');
            }

            $this->components->info($destination['name'].' works.'.(($capabilities['object_lock'] ?? false) === true ? '' : ' It has no Object Lock: whoever holds its key can delete the backups in it.'));

            return self::SUCCESS;
        });
    }
}
