<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToBrewless;
use LaravelZero\Framework\Commands\Command;

use function array_filter;
use function array_values;
use function is_array;
use function is_string;

final class DbAdoptCommand extends Command
{
    use TalksToBrewless;

    protected $signature = 'db:adopt {environment : The environment that uses the database}
        {instance : The id of the Managed Database instance at Scaleway}
        {--database= : The main database on the instance}
        {--all-databases : Back up every database on the instance, such as one per organisation}
        {--exclude=* : A database to leave out of --all-databases (repeat it for more)}';

    protected $description = 'Take a Managed Database instance you made yourself into an environment, so its backups reach it; nothing is made in it';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $database = $this->option('database');

            if (! is_string($database) || $database === '') {
                $this->components->error('Name the main database on the instance with --database.');

                return self::FAILURE;
            }

            $project = $this->project();
            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);
            $exclude = $this->option('exclude');

            $adopted = $api->post('/api/environments/'.$environment['id'].'/databases/adopt', [
                'instance' => (string) $this->argument('instance'),
                'database' => $database,
                'all_databases' => (bool) $this->option('all-databases'),
                'exclude_databases' => is_array($exclude) ? array_values(array_filter($exclude, is_string(...))) : [],
            ])['data'] ?? [];

            $this->components->info('The instance '.(string) ($adopted['name'] ?? '').' is a resource of '.$slug.' now. Nothing was made in it.');
            $this->line(($adopted['all_databases'] ?? false) === true
                ? '  Its backups take every database on it, each on its own. A new database is read from the next hourly check on.'
                : '  Its backups take the database '.$database.'.');
            $this->line('  The read-only backup user gets its rights when the backups of '.$slug.' are set up or brought in line.');

            return self::SUCCESS;
        });
    }
}
