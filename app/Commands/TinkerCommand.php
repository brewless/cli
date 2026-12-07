<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ConfirmsItIsYou;
use App\Commands\Concerns\TalksToBrewless;
use App\Support\Framework;
use LaravelZero\Framework\Commands\Command;

final class TinkerCommand extends Command
{
    use ConfirmsItIsYou;
    use TalksToBrewless;

    protected $signature = 'tinker {environment : The environment to run it in}
        {code : The PHP to run, as you would type it in tinker: "App\\Models\\User::count()"}
        {--force : Do not ask for confirmation on production}';

    protected $description = 'Run a line of PHP in an environment with tinker and show what it prints';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();

            // Tinker is PHP. A Laravel for Rust or Go application is one binary with no PHP in it, so nothing is asked of it.
            if (! Framework::hasPhp($project->framework)) {
                $name = $project->framework === Framework::LARAVEL_GO ? 'Laravel for Go' : 'Laravel for Rust';
                $this->components->error('A '.$name.' application has no tinker: it is one binary, with no PHP to run a line of.');
                $this->line('  Run one of its own console commands instead: brewless command '.$this->argument('environment').' "<command>"');

                return self::FAILURE;
            }

            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);
            $code = trim((string) $this->argument('code'));

            if ($code === '') {
                $this->components->error('Give the PHP to run: brewless tinker '.$slug.' "App\\Models\\User::count()"');

                return self::FAILURE;
            }

            // It runs against real data: on production, ask first, and show what will run.
            if (($environment['kind'] ?? '') === 'production' && ! $this->option('force') && ! $this->confirm('Run `'.$code.'` on production?')) {
                return self::SUCCESS;
            }

            // It runs in your own container, next to your database. Brewless passes it on and keeps neither the code nor the output.
            // On production Brewless also wants a mailed code first (BL-529).
            $result = $this->confirmingItIsYouWith($api, fn (): array => $api->post('/api/environments/'.$environment['id'].'/commands', ['command' => self::consoleLine($code)]))['data'] ?? [];

            $this->output->write((string) ($result['output'] ?? ''));

            if (! str_ends_with((string) ($result['output'] ?? ''), "\n")) {
                $this->newLine();
            }

            // 0 when the code ran, 1 when it threw: tinker's own exit code.
            return (int) ($result['exit_code'] ?? 1);
        });
    }

    /**
     * The console line for the code: one tinker --execute, quoted the way
     * the framework's console reads a line, so quotes, dollar signs and
     * backslashes in the code arrive as typed.
     */
    public static function consoleLine(string $code): string
    {
        return 'tinker --execute="'.addcslashes(str_replace(["\r\n", "\n", "\r"], ' ', $code), '"\\').'"';
    }
}
