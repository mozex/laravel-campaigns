<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An app's web middleware that sets a policy of its own on every answer,
 * one whose form-action would block the consent page's redirect.
 */
class SetsNarrowPolicy
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Content-Security-Policy', "form-action 'self'");

        return $response;
    }
}
