<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

use Mozex\Campaigns\Fetching\Fetcher;

/**
 * Where a code may be sent back to. A redirect is printable ASCII with no
 * backslash and no fragment, so PHP, the browser and the client read one
 * address alike; a name in another script is written in its xn-- form. On
 * https its host is a name (no IP address, no trailing dot, lower-case);
 * on http it is exactly localhost or 127.0.0.1, where a native client's
 * loopback server listens (never [::1], which a page's policy can't name).
 * A requested redirect matches a registered one exactly, except that a
 * loopback redirect's port is ignored (RFC 8252 §7.3): the client picks a
 * free port each time.
 */
class Redirects
{
    /** The longest redirect kept, as the longest link the package tracks. */
    public const MAX_LENGTH = 2048;

    /** The loopback hosts an http redirect may name. */
    public const LOOPBACK_HOSTS = ['localhost', '127.0.0.1'];

    /**
     * Whether a redirect passes the rule.
     */
    public static function allowed(string $uri): bool
    {
        if ($uri === '' || strlen($uri) > static::MAX_LENGTH || preg_match('/[^\x21-\x7E]|[\\\\#]/', $uri) === 1) {
            return false;
        }

        $parts = parse_url($uri);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (isset($parts['port']) && $parts['port'] === 0) {
            return false;
        }

        // The authority must be exactly the host and port parse_url found,
        // so a browser can't read another host out of it.
        $authority = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (! str_starts_with($uri, $parts['scheme'].'://'.$authority) || ! in_array(substr($uri, strlen($parts['scheme'].'://'.$authority), 1), ['', '/', '?'], true)) {
            return false;
        }

        return match ($parts['scheme']) {
            'https' => preg_match(Fetcher::HOST_NAME, $parts['host']) === 1,
            'http' => in_array($parts['host'], static::LOOPBACK_HOSTS, true),
            default => false,
        };
    }

    /**
     * Whether a requested redirect matches a registered one. Both must have
     * passed allowed().
     */
    public static function matches(string $requested, string $registered): bool
    {
        if ($requested === $registered) {
            return true;
        }

        $requested = static::withoutLoopbackPort($requested);

        return $requested !== null && $requested === static::withoutLoopbackPort($registered);
    }

    /**
     * Whether one of the registered redirects matches the requested one.
     *
     * @param  list<string>  $registered
     */
    public static function matchesAny(string $requested, array $registered): bool
    {
        if (! static::allowed($requested)) {
            return false;
        }

        foreach ($registered as $uri) {
            if (static::matches($requested, $uri)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a redirect goes to the person's own machine.
     */
    public static function isLoopback(string $uri): bool
    {
        return static::withoutLoopbackPort($uri) !== null;
    }

    /**
     * The redirect's origin, its port included, as a page's form-action
     * names it: scheme, host and any port, nothing more.
     */
    public static function origin(string $uri): string
    {
        $parts = (array) parse_url($uri);

        return ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * The given redirects that pass the rule, each once, in their order.
     *
     * @param  array<array-key, mixed>  $uris
     * @return list<string>
     */
    public static function kept(array $uris): array
    {
        $kept = [];

        foreach ($uris as $uri) {
            if (is_string($uri) && static::allowed($uri) && ! in_array($uri, $kept, true)) {
                $kept[] = $uri;
            }
        }

        return $kept;
    }

    /**
     * A loopback redirect with its port taken out, or null for any other.
     */
    protected static function withoutLoopbackPort(string $uri): ?string
    {
        if (preg_match('#\Ahttp://(localhost|127\.0\.0\.1)(?::\d{1,5})?([/?].*)?\z#s', $uri, $match) !== 1) {
            return null;
        }

        return 'http://'.$match[1].($match[2] ?? '');
    }
}
