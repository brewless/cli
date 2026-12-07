<?php

declare(strict_types=1);

namespace App\Support\Mcp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * What an organisation's MCP host answers to a client that has not signed in:
 * its protected resource metadata, its authorisation server metadata, and the
 * challenge on /mcp. Sends no token, and waits at most five seconds a request.
 */
class Probe
{
    public const int TIMEOUT = 5;

    /**
     * Whether the host name resolves.
     */
    public function resolves(string $host): bool
    {
        return gethostbynamel($host) !== false;
    }

    /**
     * @return array{
     *     organisation: string,
     *     endpoint: string,
     *     reachable: bool,
     *     error: string|null,
     *     tls: bool|null,
     *     metadata: array{status: int|null, resource: string|null, authorization_servers: list<string>, ok: bool},
     *     challenge: array{status: int|null, header: string|null, resource_metadata: string|null, ok: bool},
     *     switched_off: string|null,
     *     protocol_versions: list<string>|null,
     *     date: string|null,
     * }
     */
    public function organisation(string $organisation): array
    {
        $result = [
            'organisation' => $organisation,
            'endpoint' => Endpoint::url($organisation),
            'reachable' => false,
            'error' => null,
            'tls' => null,
            'metadata' => ['status' => null, 'resource' => null, 'authorization_servers' => [], 'ok' => false],
            'challenge' => ['status' => null, 'header' => null, 'resource_metadata' => null, 'ok' => false],
            'switched_off' => null,
            'protocol_versions' => null,
            'date' => null,
        ];

        try {
            $metadata = $this->request()->get(Endpoint::resourceMetadataUrl($organisation));
        } catch (ConnectionException $exception) {
            $tls = preg_match('/SSL|TLS|certificate/i', $exception->getMessage()) === 1;

            return [...$result, 'error' => $tls ? 'Its TLS certificate is not valid.' : 'It did not answer.', 'tls' => $tls ? false : null];
        }

        $result['reachable'] = true;
        $result['tls'] = str_starts_with(Endpoint::origin($organisation), 'https://') ? true : null;
        $result['date'] = $metadata->header('Date') !== '' ? $metadata->header('Date') : null;
        $document = $metadata->json();
        $servers = is_array($document) && is_array($document['authorization_servers'] ?? null) ? array_values(array_filter($document['authorization_servers'], is_string(...))) : [];
        $resource = is_array($document) && is_string($document['resource'] ?? null) ? $document['resource'] : null;

        $result['metadata'] = [
            'status' => $metadata->status(),
            'resource' => $resource,
            'authorization_servers' => $servers,
            'ok' => $metadata->status() === 200 && $resource === Endpoint::url($organisation),
        ];

        try {
            $answer = $this->request()
                ->withHeaders(['Accept' => 'application/json, text/event-stream'])
                ->post(Endpoint::url($organisation), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => (object) []]);
        } catch (ConnectionException) {
            return $result;
        }

        return [...$result, ...$this->challenge($organisation, $answer)];
    }

    /**
     * The authorisation server metadata of the organisation, or null when it does not answer with JSON.
     *
     * @return array<string, mixed>|null
     */
    public function authorisationServer(string $organisation): ?array
    {
        try {
            $response = $this->request()->get(Endpoint::serverMetadataUrl($organisation));
        } catch (ConnectionException) {
            return null;
        }

        $document = $response->json();

        return $response->status() === 200 && is_array($document) ? $document : null;
    }

    /**
     * @return array{challenge: array{status: int|null, header: string|null, resource_metadata: string|null, ok: bool}, switched_off: string|null, protocol_versions: list<string>|null}
     */
    private function challenge(string $organisation, Response $answer): array
    {
        $header = $answer->header('WWW-Authenticate');
        $metadata = preg_match('/resource_metadata="?([^",\s]+)"?/i', $header, $match) === 1 ? $match[1] : null;
        $body = $answer->json();
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : null;
        $result = is_array($body) && is_array($body['result'] ?? null) ? $body['result'] : null;

        $versions = null;

        if ($result !== null) {
            $listed = $result['supportedVersions'] ?? $result['protocolVersions'] ?? (isset($result['protocolVersion']) ? [$result['protocolVersion']] : null);
            $versions = is_array($listed) ? array_values(array_filter($listed, is_string(...))) : null;
        }

        return [
            'challenge' => [
                'status' => $answer->status(),
                'header' => $header !== '' ? $header : null,
                'resource_metadata' => $metadata,
                'ok' => $answer->status() === 401
                    && str_starts_with(strtolower($header), 'bearer')
                    && $metadata !== null
                    && parse_url($metadata, PHP_URL_HOST) === Endpoint::host($organisation),
            ],
            'switched_off' => ($error['code'] ?? null) === -32001 ? (is_string($error['message'] ?? null) ? $error['message'] : 'Brewless MCP is switched off.') : null,
            'protocol_versions' => $versions,
        ];
    }

    private function request(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting()->acceptJson();
    }
}
