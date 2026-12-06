<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The package's pages carry a secret in their address: nothing may index,
 * cache or frame them, no link on them may pass the address on, and no
 * script runs on them, an analytics tag in a published view or a CDN's
 * injected one included.
 */
class PageHeaders
{
    /**
     * The policy of every answer the package's routes give unless it sets
     * its own (the preview's and the web version's are stricter), so the
     * throttle's 429 and an error page, which the app renders, carry it too.
     * An answer made before routing (maintenance mode's) carries none. A published view keeps its own
     * stylesheet, images and fonts, from the app or any https address.
     */
    public const POLICY = "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'self'; "
        ."frame-ancestors 'none'; img-src 'self' https: data:; style-src 'self' 'unsafe-inline' https:; font-src 'self' https: data:";

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        // Unless the page set its own that already forbids storing (the open
        // pixel's adds no-cache and max-age=0). Every response has a computed
        // Cache-Control, so only its directives tell.
        if (! $response->headers->hasCacheControlDirective('no-store')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }
        // A CDN that rewrites HTML on its way (an email address obfuscated
        // behind a script the pages' policy blocks, links or scripts changed)
        // leaves alone a response marked no-transform.
        $response->headers->addCacheControlDirective('no-transform');
        $response->headers->set('X-Frame-Options', 'DENY');

        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', static::POLICY);
        }

        return $response;
    }
}
