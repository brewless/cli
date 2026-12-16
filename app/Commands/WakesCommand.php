<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ShowsLocalTimes;
use App\Commands\Concerns\TalksToBrewless;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class WakesCommand extends Command
{
    use ShowsLocalTimes;
    use TalksToBrewless;

    /** What Brewless says when it could not read the log, by its reason. */
    private const array UNAVAILABLE = [
        'no_pull_zone' => 'This environment is not behind bunny.net, so there is no request log to read.',
        'not_connected' => 'bunny.net is not connected to this organisation.',
        'logging_off' => 'Logging is off for this pull zone at bunny.net, so there is no request log to read.',
        'key_rejected' => 'bunny.net refused the API key. Check the connection in the console under Providers.',
    ];

    /** What a wake-up of the web container is put down to (BL-414). */
    private const array WAKE_CAUSES = [
        'request' => 'a request',
        'release' => 'a release going live',
        'outside_edge' => 'not through the edge',
        'estimated' => 'a request after a quiet spell (estimated)',
    ];

    /** What a start of the web container from outside the edge is put down to (BL-572). */
    private const array OUTSIDE_EDGE = [
        'cron' => 'its cron',
        'instance_swap' => 'Scaleway replaced an instance',
        'scale_up' => 'Scaleway added an instance beside a running one',
        'edge_answered' => 'a request the edge counted as its own answer, around the start',
        'unknown' => 'nothing Brewless can show',
    ];

    /** What woke another container than the web container (BL-573). */
    private const array CONTAINER_CAUSES = [
        'cron' => 'cron',
        'release' => 'a release',
        'queue_trigger' => 'its queue',
        'unknown' => 'unknown',
    ];

    /** What a cause rests on. */
    private const array EVIDENCE = [
        'schedule' => 'by its schedule',
        'container_log' => 'from the container\'s log',
        'edge_log' => 'from the edge log',
        'release' => 'by the moment of the release',
        'inferred' => 'inferred',
    ];

    /** Why Scaleway's figures per container could not be read. */
    private const array CONTAINERS_UNAVAILABLE = [
        'no_metrics' => 'Scaleway has no figures for the containers of this environment yet.',
    ];

    protected $signature = 'wakes
        {environment : The environment whose containers to look at}
        {--json : Print everything Brewless answered as JSON}';

    protected $description = 'List what reached the web container over the last day, from the edge\'s request log, and how often each container woke';

    public function handle(): int
    {
        return $this->attempt(function (): int {
            $project = $this->project();
            $api = $this->api($project->organisation);
            $slug = (string) $this->argument('environment');
            ['environment' => $environment] = $this->environment($api, $project, $slug);

            $wakers = $api->get('/api/environments/'.$environment['id'].'/wakers')['data'] ?? [];
            $wakers = is_array($wakers) ? $wakers : [];
            $unavailable = $wakers['unavailable'] ?? null;
            $logUnreadable = is_string($unavailable) && $unavailable !== '';

            if ($this->option('json') === true) {
                $this->line((string) json_encode($wakers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return $logUnreadable ? self::FAILURE : self::SUCCESS;
            }

            if ($logUnreadable) {
                $this->components->warn(self::UNAVAILABLE[$unavailable] ?? 'bunny.net could not be reached. Try again in a moment.');
                $this->containers($wakers);

                return self::FAILURE;
            }

            $this->newLine();
            $this->line('  '.number_format((int) ($wakers['origin_requests'] ?? 0)).' requests reached the web container of <options=bold>'.$slug.'</> in the last '.(int) ($wakers['hours'] ?? 24).' hours.');

            $paths = is_array($wakers['paths'] ?? null) ? $wakers['paths'] : [];

            if ($paths !== []) {
                $this->table(['Address', 'Requests', 'Cache status'], array_map(static fn (array $path): array => [
                    OutputFormatter::escape((string) ($path['path'] ?? '')),
                    number_format((int) ($path['requests'] ?? 0)),
                    implode(', ', array_map(
                        static fn (string $status, int $count): string => ($status === '-' ? 'no cache' : $status).' '.number_format($count),
                        array_keys((array) ($path['statuses'] ?? [])),
                        array_values((array) ($path['statuses'] ?? [])),
                    )),
                ], $paths));
            }

            if (($wakers['complete'] ?? true) === false) {
                $this->line('  <fg=gray>The zone had more requests than were read: these are counted from the newest.</>');
            }

            if ((int) ($wakers['storage_requests'] ?? 0) > 0) {
                $this->line('  <fg=gray>'.number_format((int) $wakers['storage_requests']).' requests for built files went to your storage zone instead; they do not wake the container.</>');
            }

            if ((int) ($wakers['page_requests'] ?? 0) > 0) {
                $this->line('  <fg=gray>'.number_format((int) $wakers['page_requests']).' requests were pages the edge took from your storage zone (edge.keep_pages), so they never reached the container.</>');
            }

            if ((int) ($wakers['edge_requests'] ?? 0) > 0) {
                $this->line('  <fg=gray>'.number_format((int) $wakers['edge_requests']).' requests were answered by the edge itself, so they never reached the container: plain HTTP sent on to https, and scanner addresses it refused.</>');
            }

            if ((int) ($wakers['mcp_requests'] ?? 0) > 0) {
                $this->line('  <fg=gray>'.number_format((int) $wakers['mcp_requests']).' requests to your MCP server were answered by the edge itself (brewless:mcp), so they never reached the container: the discovery of a new session, and with edge.mcp_challenge the 401 for a request without a token. Tool calls are counted above.</>');
            }

            if ((int) ($wakers['versioned_requests'] ?? 0) > 0) {
                $this->line('  <fg=gray>'.number_format((int) $wakers['versioned_requests']).' of the requests above asked for a file with a version (?v=). bunny.net\'s log does not say whether your storage zone or your container answered those, so they are counted as your container\'s.</>');
            }

            if (($wakers['pages_known'] ?? true) === false) {
                $this->line('  <fg=gray>Your storage zone holds more folders of pages than are read at once, so some pages may still be counted above as if the container answered them.</>');
            }

            $this->line('  <fg=gray>Of a query string only the names are shown. Read from bunny.net\'s log, which keeps three days; nothing is asked of the container.</>');

            $this->wakeUps($wakers);
            $this->containers($wakers);

            return self::SUCCESS;
        });
    }

    /**
     * The moments the web container woke, newest first, with what woke it (BL-414, BL-572).
     * An older Brewless without them shows nothing here.
     *
     * @param  array<string, mixed>  $wakers
     */
    private function wakeUps(array $wakers): void
    {
        $wakes = is_array($wakers['wakes'] ?? null) ? array_values(array_filter($wakers['wakes'], 'is_array')) : [];

        if ($wakes !== [] || array_key_exists('wake_count', $wakers)) {
            $count = (int) ($wakers['wake_count'] ?? count($wakes));
            $how = ($wakers['wakes_measured'] ?? false) === true ? 'by its own log' : 'estimated from the edge log';

            $this->newLine();
            $this->line('  The web container woke '.number_format($count).' '.($count === 1 ? 'time' : 'times').' in the last '.(int) ($wakers['hours'] ?? 24).' hours ('.$how.').');
        }

        if ($wakes !== []) {
            $this->table(['Woke at', 'Cause', 'What'], array_map(fn (array $wake): array => [
                $this->localMoment($wake['at'] ?? null),
                self::WAKE_CAUSES[(string) ($wake['cause'] ?? '')] ?? OutputFormatter::escape((string) ($wake['cause'] ?? '')),
                $this->wakeDetail($wake),
            ], $wakes));
        }

        $added = (int) ($wakers['added_instances'] ?? 0);

        if ($added > 0) {
            $this->line('  <fg=gray>'.number_format($added).' '.($added === 1 ? 'time' : 'times').' Scaleway started an instance beside one that was running; those are not wake-ups.</>');
        }
    }

    /**
     * @param  array<string, mixed>  $wake
     */
    private function wakeDetail(array $wake): string
    {
        $detail = $wake['cause_detail'] ?? null;

        if (($wake['cause'] ?? null) === 'outside_edge' && is_string($detail) && $detail !== '') {
            $text = $detail === 'cron' && is_string($wake['cron'] ?? null)
                ? 'cron '.OutputFormatter::escape($wake['cron'])
                : (self::OUTSIDE_EDGE[$detail] ?? OutputFormatter::escape($detail));

            return $text.$this->evidence($wake['evidence'] ?? null);
        }

        $parts = array_filter([
            OutputFormatter::escape((string) ($wake['path'] ?? '')),
            is_string($wake['client'] ?? null) ? OutputFormatter::escape($wake['client']) : '',
            is_string($wake['host'] ?? null) ? OutputFormatter::escape($wake['host']) : '',
        ], static fn (string $part): bool => $part !== '');

        return implode(' · ', $parts);
    }

    private function evidence(mixed $evidence): string
    {
        return is_string($evidence) && $evidence !== ''
            ? ' <fg=gray>('.(self::EVIDENCE[$evidence] ?? OutputFormatter::escape($evidence)).')</>'
            : '';
    }

    /**
     * Every container of the environment with how often it woke and how long it was awake,
     * from Scaleway's own figures (BL-573). An older Brewless without them shows nothing here.
     *
     * @param  array<string, mixed>  $wakers
     */
    private function containers(array $wakers): void
    {
        $unavailable = $wakers['containers_unavailable'] ?? null;

        if (is_string($unavailable) && $unavailable !== '') {
            $this->newLine();
            $this->components->warn(self::CONTAINERS_UNAVAILABLE[$unavailable] ?? 'Scaleway\'s figures per container could not be read ('.OutputFormatter::escape($unavailable).').');
        }

        $containers = is_array($wakers['containers'] ?? null) ? array_values(array_filter($wakers['containers'], 'is_array')) : [];

        if ($containers === []) {
            return;
        }

        $this->newLine();
        $this->line('  Every container, from Scaleway\'s own figures:');

        $this->table(['Container', 'Woke (24 h)', 'Awake (24 h)', 'What woke it', 'Woke per day, newest first'], array_map(function (array $container): array {
            $day = is_array($container['last_24h'] ?? null) ? $container['last_24h'] : null;
            $days = is_array($container['days'] ?? null) ? array_filter($container['days'], 'is_array') : [];

            return [
                OutputFormatter::escape((string) ($container['name'] ?? '')).(isset($container['role']) && $container['role'] !== $container['name'] ? ' <fg=gray>('.OutputFormatter::escape((string) $container['role']).')</>' : ''),
                $day === null ? '-' : number_format((int) ($day['wakes'] ?? 0)),
                $day === null ? '-' : $this->awake((int) ($day['awake_seconds'] ?? 0)),
                $day === null ? '' : $this->causes($container, $day),
                implode(' ', array_map(static fn (array $one): string => number_format((int) ($one['wakes'] ?? 0)), $days)),
            ];
        }, $containers));

        $listed = false;

        foreach ($containers as $container) {
            $starts = is_array($container['last_24h']['starts'] ?? null) ? array_values(array_filter($container['last_24h']['starts'], 'is_array')) : [];

            if ($starts === [] || ! $this->output->isVerbose()) {
                $listed = $listed || $starts !== [];

                continue;
            }

            $this->line('  Starts of <options=bold>'.OutputFormatter::escape((string) ($container['name'] ?? '')).'</>, newest first:');
            $this->table(['Started at', 'Cause'], array_map(fn (array $start): array => [
                $this->localMoment($start['at'] ?? null),
                $this->cause((string) ($start['cause_detail'] ?? ''), $start['cron'] ?? null).$this->evidence($start['evidence'] ?? null),
            ], $starts));
        }

        if ($listed) {
            $this->line('  <fg=gray>Run with -v to list each start of a container, or --json for everything.</>');
        }

        $this->line('  <fg=gray>A wake-up put down to a queue is inferred: Brewless never reads a message. Nothing is asked of a container.</>');
    }

    /**
     * What woke one container over the last day, most first. Brewless names a cron as
     * `cron:<name>`; a list of `{cause_detail, cron, wakes}` is read as well.
     *
     * @param  array<string, mixed>  $container
     * @param  array<string, mixed>  $day
     */
    private function causes(array $container, array $day): string
    {
        $causes = $day['causes'] ?? null;

        if (! is_array($causes)) {
            return ($container['role'] ?? null) === 'web' ? 'see the wake-ups above' : '';
        }

        $counted = [];

        foreach ($causes as $key => $value) {
            if (is_array($value)) {
                $counted[] = [$this->cause((string) ($value['cause_detail'] ?? ''), $value['cron'] ?? null), (int) ($value['wakes'] ?? 0)];
            } elseif (is_string($key)) {
                [$cause, $cron] = str_contains($key, ':') ? explode(':', $key, 2) : [$key, null];
                $counted[] = [$this->cause($cause, $cron), (int) $value];
            }
        }

        return implode(', ', array_map(static fn (array $one): string => $one[0].' '.number_format($one[1]), $counted));
    }

    private function cause(string $cause, mixed $cron): string
    {
        if ($cause === 'cron' && is_string($cron) && $cron !== '') {
            return 'cron '.OutputFormatter::escape($cron);
        }

        return self::CONTAINER_CAUSES[$cause] ?? OutputFormatter::escape($cause);
    }

    private function awake(int $seconds): string
    {
        return match (true) {
            $seconds >= 3600 => intdiv($seconds, 3600).' h '.intdiv($seconds % 3600, 60).' min',
            $seconds >= 60 => intdiv($seconds, 60).' min',
            default => $seconds.' s',
        };
    }
}
