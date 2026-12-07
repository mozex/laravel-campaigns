<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Mozex\Campaigns\OAuth\SignIn;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every route of the sign-in passes here. While the app has no login page
 * to send a person to, each answers 404, as if it weren't there, so a chat
 * app finds nothing to sign in to. No answer is cached. With `cors`, any
 * origin may read the answer, without credentials (none of these routes
 * reads a cookie), and a browser's preflight is answered here. With `page`,
 * the policy the consent page asked for (POLICY, a request attribute) is
 * the answer's.
 */
class OAuthEndpoint
{
    /** The headers a browser-based MCP client sends: JSON or a form, and its protocol version. */
    public const ALLOWED_HEADERS = 'Content-Type, MCP-Protocol-Version';

    /** The request attribute holding the consent page's Content-Security-Policy. */
    public const POLICY = 'campaigns.oauth.policy';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        if (SignIn::login() === null) {
            abort(404);
        }

        $cors = in_array('cors', $options, true);

        if ($cors && $request->isMethod('OPTIONS')) {
            $methods = array_values(array_diff($request->route()?->methods() ?? [], ['HEAD', 'OPTIONS']));

            return response('', 204, [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => implode(', ', [...$methods, 'OPTIONS']),
                'Access-Control-Allow-Headers' => static::ALLOWED_HEADERS,
                'Access-Control-Max-Age' => '3600',
                'Cache-Control' => 'no-store',
            ]);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        if ($cors) {
            $response->headers->set('Access-Control-Allow-Origin', '*');
        }

        // The consent page's own policy, set after the app's web middleware
        // ran, so none of it can narrow the form-action its redirect needs.
        $policy = $request->attributes->get(static::POLICY);

        if (in_array('page', $options, true) && is_string($policy)) {
            $response->headers->set('Content-Security-Policy', $policy);
        }

        return $response;
    }
}
