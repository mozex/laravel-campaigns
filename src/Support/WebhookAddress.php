<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

/**
 * The address a driver's service posts its webhooks to, and how a service's
 * stored address is matched against it. Built on the links' base in its
 * canonical form, never the request's host, so a command run on a server
 * behind another name still names the address delivered mail's service
 * uses. A service may keep an address as it was typed, so two addresses
 * match with the scheme and host in any case, a default port or none, and
 * a trailing slash or none.
 */
class WebhookAddress
{
    /**
     * The app's webhook address for the driver by that name.
     */
    public static function for(string $driver): string
    {
        return Links::canonicalBase().route('campaigns.webhooks', ['driver' => $driver], false);
    }

    /**
     * Whether two addresses name the same webhook.
     */
    public static function same(string $first, string $second): bool
    {
        return static::comparable($first) === static::comparable($second);
    }

    /**
     * An address in the form addresses are compared in: scheme and host
     * lower-cased, no default port, no trailing slash on its path. One that
     * doesn't parse is compared as written, less a trailing slash.
     */
    protected static function comparable(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return rtrim($url, '/');
        }

        $scheme = strtolower($parts['scheme']);
        $port = isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80) ? ':'.$parts['port'] : '';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.strtolower($parts['host']).$port.rtrim($parts['path'] ?? '', '/').$query;
    }
}
