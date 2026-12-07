<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\ConfiguresMcp;
use App\Commands\Concerns\TalksToBrewless;
use App\Support\Mcp\Clients;
use App\Support\Mcp\Endpoint;
use App\Support\Mcp\Probe;
use DateTimeImmutable;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Throwable;

final class McpDoctorCommand extends Command
{
    use ConfiguresMcp;
    use TalksToBrewless;

    /** How far this machine's clock may be off before OAuth goes wrong. */
    private const int CLOCK_SKEW = 60;

    protected $signature = 'mcp:doctor
        {--organisation=* : Only these organisations; repeat it for several}';

    protected $description = 'Find out, per organisation, why Brewless MCP does not work in an AI client';

    private bool $failed = false;

    public function handle(Clients $clients, Probe $probe): int
    {
        return $this->attempt(function () use ($clients, $probe): int {
            $given = $this->givenOrganisations();
            ['entries' => $entries, 'problems' => $problems] = $clients->entries();

            $organisations = $given !== [] ? $given : array_values(array_unique(array_filter(array_column($entries, 'organisation'), is_string(...))));
            sort($organisations);
            $other = array_values(array_filter($entries, static fn (array $entry): bool => $entry['organisation'] === null));

            if ($organisations === [] && $other === []) {
                throw new RuntimeException('No AI client on this machine has Brewless MCP. Pass --organisation=<slug> to check an organisation, or run: brewless mcp:install');
            }

            foreach ($organisations as $organisation) {
                $this->organisation($organisation, $entries, $probe);
            }

            $this->newLine();
            $this->line('  <options=bold>This machine</>');

            foreach ($other as $entry) {
                $this->failing($entry['label'].': '.$entry['name'].' points at '.$entry['url'].', which is not an organisation\'s server. Brewless MCP is on each organisation\'s own host now: run brewless mcp:install --organisation=<slug>, then remove '.$entry['name'].' from '.Clients::display($entry['file']).'.');
            }

            foreach ($problems as $problem) {
                $this->failing(Clients::display($problem['file']).' is not valid JSON, so '.$problem['client'].' may not read it either.');
            }

            $this->clients($clients);

            $proxy = getenv('HTTPS_PROXY') ?: getenv('https_proxy');

            if (is_string($proxy) && $proxy !== '') {
                $this->note('HTTPS_PROXY is set: requests from this machine and from your AI clients go through a proxy, which must let the organisation hosts through.');
            }

            return $this->failed ? self::FAILURE : self::SUCCESS;
        });
    }

    /**
     * @param  list<array{client: string, label: string, name: string, url: string, scope: string, file: string, organisation: string|null}>  $entries
     */
    private function organisation(string $organisation, array $entries, Probe $probe): void
    {
        $host = Endpoint::host($organisation);
        $endpoint = Endpoint::url($organisation);
        $origin = Endpoint::origin($organisation);

        $this->newLine();
        $this->line('  <options=bold>'.$organisation.'</> '.$endpoint);

        foreach ($entries as $entry) {
            if ($entry['organisation'] !== $organisation) {
                continue;
            }

            $entry['url'] === $endpoint
                ? $this->passing($entry['label'].' has '.$entry['name'].' ('.$entry['scope'].').')
                : $this->failing($entry['label'].' has '.$entry['name'].' pointing at '.$entry['url'].', not '.$endpoint.'. Run: brewless mcp:install --organisation='.$organisation.' --client='.$entry['client']);
        }

        if (! $probe->resolves($host)) {
            $this->failing($host.' does not resolve. Check the organisation\'s name, and your DNS.');

            return;
        }

        $this->passing($host.' resolves.');

        $result = $probe->organisation($organisation);

        if (! $result['reachable']) {
            $result['tls'] === false
                ? $this->failing('The TLS certificate of '.$host.' is not valid. A proxy that inspects traffic is a common cause.')
                : $this->failing($host.' does not answer within '.Probe::TIMEOUT.' seconds, or refused the connection.');

            return;
        }

        if ($result['tls'] === true) {
            $this->passing('The TLS certificate of '.$host.' is valid.');
        }

        $metadata = $result['metadata'];

        match (true) {
            $metadata['status'] !== 200 => $this->failing('The protected resource metadata answers '.$metadata['status'].', not 200.'),
            $metadata['resource'] !== $endpoint => $this->failing('The protected resource metadata names '.($metadata['resource'] ?? 'no resource').', not '.$endpoint.'.'),
            ! in_array($origin, $metadata['authorization_servers'], true) => $this->failing('The protected resource metadata does not name '.$origin.' as its authorisation server.'),
            default => $this->passing('The protected resource metadata names '.$endpoint.' and its authorisation server.'),
        };

        $server = $probe->authorisationServer($organisation);

        if ($server === null) {
            $this->failing('The authorisation server metadata of '.$host.' does not answer.');
        } else {
            $problems = array_filter([
                ($server['issuer'] ?? null) !== $origin ? 'its issuer is '.(is_string($server['issuer'] ?? null) ? $server['issuer'] : 'missing').', not '.$origin : null,
                ! in_array('S256', (array) ($server['code_challenge_methods_supported'] ?? []), true) ? 'it does not offer PKCE with S256' : null,
                ($server['client_id_metadata_document_supported'] ?? false) !== true ? 'it does not take client ID metadata documents' : null,
            ]);

            $problems === []
                ? $this->passing('The authorisation server metadata is as AI clients expect.')
                : $this->failing('The authorisation server metadata is not as expected: '.implode('; ', $problems).'.');
        }

        $challenge = $result['challenge'];

        match (true) {
            $result['switched_off'] !== null => $this->failing('Brewless MCP is switched off: '.$result['switched_off']),
            $challenge['ok'] => $this->passing('/mcp asks for a sign-in the way AI clients expect.'),
            $challenge['status'] === 401 => $this->failing('/mcp answers 401 without a Bearer challenge that points at '.$host.'.'),
            default => $this->failing('/mcp answers '.($challenge['status'] ?? 'nothing').' to a request without a sign-in, not 401.'),
        };

        $this->clock($result['date']);
    }

    private function clock(?string $date): void
    {
        if ($date === null) {
            return;
        }

        try {
            $skew = abs(time() - (new DateTimeImmutable($date))->getTimestamp());
        } catch (Throwable) {
            return;
        }

        $skew > self::CLOCK_SKEW
            ? $this->caution('The clock of this machine is '.$skew.' seconds off the server\'s. Signing in fails when it is far off: set the clock right.')
            : $this->passing('The clock of this machine agrees with the server\'s.');
    }

    /**
     * The command lines of the clients on this machine, and whether they are new enough.
     */
    private function clients(Clients $clients): void
    {
        foreach ($clients->all() as $client) {
            if ($client->binary === null || ! $client->hasCli()) {
                continue;
            }

            $result = Process::timeout(10)->run([$client->binary, '--version']);
            $version = preg_match('/(\d+\.\d+(?:\.\d+)?)/', $result->output(), $match) === 1 ? $match[1] : null;
            $minimum = Clients::MINIMUM_VERSIONS[$client->key] ?? null;

            match (true) {
                $version === null => $this->caution($client->label.' ('.$client->binary.') did not say its version.'),
                $minimum !== null && version_compare($version, $minimum, '<') => $this->caution($client->label.' is '.$version.'; Brewless MCP is known to work from '.$minimum.'. Update it.'),
                default => $this->passing($client->label.' '.$version.'.'),
            };
        }
    }

    private function passing(string $message): void
    {
        $this->line('  <fg=green>✓</> '.$this->escape($message));
    }

    private function caution(string $message): void
    {
        $this->line('  <fg=yellow>!</> '.$this->escape($message));
    }

    private function note(string $message): void
    {
        $this->line('  <fg=gray>i</> '.$this->escape($message));
    }

    private function failing(string $message): void
    {
        $this->failed = true;
        $this->line('  <fg=red>✗</> '.$this->escape($message));
    }
}
