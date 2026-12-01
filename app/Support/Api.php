<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The api of one organisation, through the door of the command line client:
 * the same api the console uses, with a token instead of a session.
 */
final class Api
{
    public function __construct(
        private readonly string $organisation,
        private readonly ?string $token = null,
        /** The token came from BREWLESS_API_TOKEN rather than from `brewless login`. */
        private readonly bool $fromEnvironment = false,
    ) {}

    public function baseUrl(): string
    {
        return config('brewless.scheme').'://'.$this->organisation.'.'.config('brewless.host').'/cli';
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->answer(fn (PendingRequest $request): Response => $request->get($this->baseUrl().$path, $query));
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $path): array
    {
        return $this->answer(fn (PendingRequest $request): Response => $request->delete($this->baseUrl().$path));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = []): array
    {
        return $this->answer(fn (PendingRequest $request): Response => $request->post($this->baseUrl().$path, $body));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function put(string $path, array $body = []): array
    {
        return $this->answer(fn (PendingRequest $request): Response => $request->put($this->baseUrl().$path, $body));
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @return array<string, mixed>
     */
    private function answer(callable $send): array
    {
        $request = Http::acceptJson()->connectTimeout(10)->timeout(60);

        if ($this->token !== null) {
            $request = $request->withToken($this->token);
        }

        try {
            $response = $send($request);
        } catch (ConnectionException) {
            throw new ApiException('Could not reach '.$this->organisation.'.'.config('brewless.host').'. Check the organisation name and your connection.', 0);
        }

        if ($response->successful()) {
            $json = $response->json();

            return is_array($json) ? $json : [];
        }

        throw new ApiException($this->explain($response), $response->status(), is_string($response->json('error')) ? $response->json('error') : null, $this->errors($response));
    }

    private function explain(Response $response): string
    {
        return match ($response->status()) {
            401 => $this->fromEnvironment
                ? 'Brewless refused the token in BREWLESS_API_TOKEN for '.$this->organisation.'. It was revoked, the person who made it left the organisation, or it belongs to another organisation. Make a new one under Pipeline tokens on the Account page of the console.'
                : 'You are not signed in to '.$this->organisation.', or the sign-in has ended. Run: brewless login '.$this->organisation,
            403 => is_array($response->json())
                ? 'You may not do this in '.$this->organisation.'. Deploying takes the owner or admin role.'
                : $this->blockedByFirewall($response),
            404 => 'Brewless does not know that here. Check the organisation, the application and the environment.',
            423 => 'This organisation is blocked.',
            422 => $this->firstError($response),
            default => is_string($response->json('message')) && $response->status() < 500
                ? $response->json('message')
                : 'Brewless answered with an error ('.$response->status().'). Try again in a moment.',
        };
    }

    /**
     * A 403 without a JSON body did not come from Brewless: the firewall in
     * front of it (bunny.net Shield) refused the request. Its page names a
     * request ID, which finds the rule in bunny.net's log.
     */
    private function blockedByFirewall(Response $response): string
    {
        $reference = preg_match('/Request ID:\s*([A-Za-z0-9-]+)/', $response->body(), $match) === 1 ? ' Request ID: '.$match[1].'.' : '';

        return 'The firewall in front of '.$this->organisation.'.'.config('brewless.host').' blocked this request; Brewless did not see it.'.$reference.' Try again later, or tell Brewless.';
    }

    /**
     * Every message the server gave per field, when it refused the request.
     *
     * @return array<string, list<string>>
     */
    private function errors(Response $response): array
    {
        $errors = [];

        foreach (is_array($response->json('errors')) ? $response->json('errors') : [] as $field => $messages) {
            if (is_array($messages)) {
                $errors[(string) $field] = array_values(array_filter($messages, is_string(...)));
            }
        }

        return $errors;
    }

    /**
     * What the server said about the request, already in words for a person.
     */
    private function firstError(Response $response): string
    {
        $errors = $response->json('errors');

        if (is_array($errors)) {
            foreach ($errors as $messages) {
                if (is_array($messages) && is_string($messages[0] ?? null)) {
                    return $messages[0];
                }
            }
        }

        return is_string($response->json('message')) ? $response->json('message') : 'Brewless refused the request.';
    }
}
