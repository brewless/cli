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
    ) {
        if (! Project::isOrganisation($organisation)) {
            throw new ApiException('"'.$organisation.'" cannot be an organisation: lowercase letters, digits and dashes, as in <organisation>.'.config('brewless.host').'.', 0);
        }
    }

    /**
     * @throws ApiException when the address would not be the organisation's own host, so the token never leaves for another
     */
    public function baseUrl(): string
    {
        $host = $this->organisation.'.'.config('brewless.host');
        $url = config('brewless.scheme').'://'.$host.'/cli';

        // The host the client is configured with may carry a port (brewless.test:8443); the URL's host does not.
        $expected = $this->organisation.'.'.parse_url('//'.config('brewless.host'), PHP_URL_HOST);

        if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== strtolower($expected)) {
            throw new ApiException('"'.$this->organisation.'" cannot be an organisation: lowercase letters, digits and dashes, as in <organisation>.'.config('brewless.host').'.', 0);
        }

        return $url;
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
        return $this->answer(fn (PendingRequest $request): Response => $request->post($this->baseUrl().$path, self::encodeManifest($body)));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function put(string $path, array $body = []): array
    {
        return $this->answer(fn (PendingRequest $request): Response => $request->put($this->baseUrl().$path, self::encodeManifest($body)));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function patch(string $path, array $body = []): array
    {
        return $this->answer(fn (PendingRequest $request): Response => $request->patch($this->baseUrl().$path, $body));
    }

    /**
     * A file rather than JSON, such as the Recovery Kit's zip: saved next to
     * the target first, so a failed download leaves what is there alone.
     *
     * @return string|null the value of the header asked for, if the answer had it
     */
    public function download(string $path, string $file, ?string $header = null): ?string
    {
        $part = $file.'.part';
        $request = Http::accept('*/*')->connectTimeout(10)->timeout(300)->sink($part);

        if ($this->token !== null) {
            $request = $request->withToken($this->token);
        }

        try {
            $response = $request->get($this->baseUrl().$path);
        } catch (ConnectionException) {
            @unlink($part);

            throw new ApiException('Could not reach '.$this->organisation.'.'.config('brewless.host').'. Check the organisation name and your connection.', 0);
        }

        if (! $response->successful()) {
            $failure = new ApiException($this->explain($response), $response->status(), $this->code($response), $this->errors($response));
            @unlink($part);

            throw $failure;
        }

        chmod($part, 0600);

        if (! rename($part, $file)) {
            @unlink($part);

            throw new ApiException('Could not write '.$file.'.', 0);
        }

        return $header !== null && $response->header($header) !== '' ? $response->header($header) : null;
    }

    /**
     * brewless.yml goes as base64 JSON in `manifest_encoded` (BL-422). The WAF in front of
     * brewless.eu reads a request body, and `edge.refuse` lists exactly the paths it blocks
     * (`/wp-config.php.bak`, `/env`): sent as they are, the plan and the deploy were refused.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function encodeManifest(array $body): array
    {
        if (! is_array($body['manifest'] ?? null)) {
            return $body;
        }

        $body['manifest_encoded'] = base64_encode((string) json_encode($body['manifest'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        unset($body['manifest']);

        return $body;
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

        throw new ApiException($this->explain($response), $response->status(), $this->code($response), $this->errors($response));
    }

    /**
     * What kind of refusal it is, for a command that can do something about
     * it: `error`, or `code` as Brewless names a refusal that asks for a step
     * first (`reauthentication_required`, BL-398).
     */
    private function code(Response $response): ?string
    {
        foreach (['error', 'code'] as $field) {
            if (is_string($response->json($field))) {
                return $response->json($field);
            }
        }

        return null;
    }

    private function explain(Response $response): string
    {
        return match ($response->status()) {
            401 => $this->fromEnvironment
                ? 'Brewless refused the token in BREWLESS_API_TOKEN for '.$this->organisation.'. It was revoked, the person who made it left the organisation, or it belongs to another organisation. Make a new one under Pipeline tokens on the Account page of the console.'
                : 'You are not signed in to '.$this->organisation.', or the sign-in has ended. Run: brewless login '.$this->organisation,
            // Brewless itself answers a 403 in JSON; the firewall in front of it does not (BL-422).
            403 => is_array($response->json())
                ? $this->forbidden($response)
                : 'The firewall in front of '.$this->organisation.'.'.config('brewless.host').' refused the request: something in it looked like an attack. Your role was not the reason. Update the client (composer global update brewless/cli) and try again.',
            404 => 'Brewless does not know that here. Check the organisation, the application and the environment.',
            423 => 'This organisation is blocked.',
            422 => $this->firstError($response),
            default => is_string($response->json('message')) && $response->status() < 500
                ? $response->json('message')
                : 'Brewless answered with an error ('.$response->status().'). Try again in a moment.',
        };
    }

    /**
     * Brewless refuses for more than one reason: a role, a right such as
     * Commands, or a step it wants first. Laravel's own text says none of that.
     */
    private function forbidden(Response $response): string
    {
        if ($this->code($response) === 'reauthentication_required') {
            return 'Brewless wants you to confirm it is you first, and this command cannot ask for that. Update the client (composer global update brewless/cli) and try again.';
        }

        $message = $response->json('message');

        if (is_string($message) && $message !== '' && $message !== 'This action is unauthorized.') {
            return $message;
        }

        return 'You may not do this in '.$this->organisation.': your role or your rights there do not allow it. An owner or admin can change them on the Members page of the console.';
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
