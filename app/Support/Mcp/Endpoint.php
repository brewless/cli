<?php

declare(strict_types=1);

namespace App\Support\Mcp;

use RuntimeException;

/**
 * Where Brewless MCP of an organisation answers: on the organisation's own
 * host, https://<organisation>.<host>/mcp, with its own authorisation server.
 * There is no central MCP host.
 */
final class Endpoint
{
    /** An organisation becomes one label of a host name. */
    public const string ORGANISATION = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D';

    /** Hosts under the Brewless domain that belong to the platform, not to an organisation. */
    public const array NOT_ORGANISATIONS = ['mcp', 'www', 'app', 'api', 'admin', 'console', 'docs', 'cli', 'auth', 'status', 'test'];

    public const string PATH = '/mcp';

    public static function organisation(string $organisation): string
    {
        $organisation = strtolower(trim($organisation));

        if (preg_match(self::ORGANISATION, $organisation) !== 1) {
            throw new RuntimeException('"'.$organisation.'" cannot be an organisation: lowercase letters, digits and dashes, as in <organisation>.'.self::domain().'.');
        }

        return $organisation;
    }

    public static function domain(): string
    {
        return (string) config('brewless.host');
    }

    public static function host(string $organisation): string
    {
        return $organisation.'.'.self::domain();
    }

    /**
     * The organisation's host with its scheme: the issuer of its authorisation server.
     */
    public static function origin(string $organisation): string
    {
        return config('brewless.scheme').'://'.self::host($organisation);
    }

    public static function url(string $organisation): string
    {
        return self::origin($organisation).self::PATH;
    }

    public static function resourceMetadataUrl(string $organisation): string
    {
        return self::origin($organisation).'/.well-known/oauth-protected-resource'.self::PATH;
    }

    public static function serverMetadataUrl(string $organisation): string
    {
        return self::origin($organisation).'/.well-known/oauth-authorization-server';
    }

    /**
     * Where a person sees and revokes their own MCP connections: Account, MCP connections.
     */
    public static function consoleUrl(string $organisation): string
    {
        return self::origin($organisation).'/account/mcp';
    }

    /**
     * A URL given with --url: https, or http only for a host on this machine.
     */
    public static function override(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $local = $host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.test') || str_ends_with($host, '.localhost');

        if ($host === '' || ! in_array($scheme, ['https', 'http'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('--url must be a full address, such as https://acme.'.self::domain().self::PATH.'.');
        }

        if ($scheme !== 'https' && ! $local) {
            throw new RuntimeException('--url must use https; plain http is only for localhost or a .test host.');
        }

        return $url;
    }

    /**
     * The organisation an MCP URL belongs to: the label directly under the
     * Brewless domain. Null for any other host, and for the platform's own.
     */
    public static function organisationOf(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $suffix = '.'.self::domain();

        if (! str_ends_with($host, $suffix)) {
            return null;
        }

        $label = substr($host, 0, -strlen($suffix));

        if (preg_match(self::ORGANISATION, $label) !== 1 || in_array($label, self::NOT_ORGANISATIONS, true)) {
            return null;
        }

        return $label;
    }

    /**
     * Whether a URL is on the Brewless domain at all, an organisation's host or not.
     */
    public static function isBrewless(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === self::domain() || str_ends_with($host, '.'.self::domain());
    }

    /**
     * The entry name of an organisation in an AI client.
     */
    public static function entryName(string $organisation): string
    {
        return 'brewless-'.$organisation;
    }
}
