<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Mozex\Campaigns\Http\Middleware\PageHeaders;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\OAuth\SignIn;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requests campaigns:check sends through the app's own HTTP kernel, as
 * from outside, to the package's routes: whatever the app put in front of
 * them (its global middleware, a maintenance mode, a CSRF check, a cached
 * route list) answers as it would a visitor. Each goes to the links' base's
 * scheme and host, is handled, then terminated, and what a request changes
 * in a console process is put back after it: the container's request (and
 * with it the URL generator's), the default guard, the locale and a session
 * the request started.
 *
 * Outside the test runner, the app's CSRF check runs here as it does on the
 * web, so a 419 is named as its refusal; under it, Laravel skips the check,
 * so a 419 there is some other middleware's and named as any other status.
 *
 * terminate() runs the app's terminating and deferred callbacks once per
 * probe, so the command is for the console only, never Artisan::call() from
 * a web request, whose own callbacks would run early.
 */
class RouteProbes
{
    /**
     * A mail app's one-click unsubscribe, posted to a link no email holds:
     * the package's route answers its own empty 404. Whether the route was
     * reached is read from the request itself, since the app's global
     * middleware wraps the pages' own and may change their headers; a
     * policy other than the pages' is a line of its own.
     *
     * @return list<SetupCheck>
     */
    public static function pages(): array
    {
        $request = static::make('POST', 'campaigns/u/'.Str::random(40), ['List-Unsubscribe' => 'One-Click']);
        $response = static::send($request);
        $status = $response->getStatusCode();
        $reached = $request->route()?->getName() === 'campaigns.unsubscribe.submit';

        if ($status === 404 && $reached) {
            return [
                SetupCheck::ok('pages', 'a mail app\'s one-click unsubscribe reaches the package\'s pages.'),
                $response->headers->get('Content-Security-Policy') === PageHeaders::POLICY
                    ? SetupCheck::ok('page policy', 'the pages answer under their own Content-Security-Policy.')
                    : SetupCheck::warn('page policy', 'the app replaced the pages\' Content-Security-Policy (a global middleware of its own setting another), so scripts may run on pages whose address carries a person\'s token: leave the header alone under /campaigns/*.'),
            ];
        }

        $what = 'a one-click unsubscribe posted to /campaigns/u/...';

        return [SetupCheck::fail('pages', match (true) {
            $status >= 300 && $status < 400 => "{$what} is redirected ({$status}".static::location($response).'), which RFC 8058 allows no mail app to follow: a middleware in front of /campaigns/* (a login, a locale or an https redirect) must leave it alone.',
            $status === 419 && ! app()->runningUnitTests() => "{$what} is refused by a CSRF check (419): /campaigns/* must stay outside the app's web middleware and its CSRF check.",
            $status === 503 => "{$what} is answered 503: a maintenance mode or middleware of the app's turns it away, though the package keeps /campaigns/* up during php artisan down.",
            $status === 404 => "{$what} is answered by a 404 that isn't the package's: its route isn't reached (a route list cached before the install, or a route of the app's taking the path first).",
            default => "{$what} is answered {$status} rather than the package's 404.",
        })];
    }

    /**
     * The MCP server answering 401 to a request with no token, then the
     * sign-in's two documents while it answers, none of them while the app
     * is down for maintenance, which they answer 503 to as the app does.
     *
     * @return list<SetupCheck>
     */
    public static function server(): array
    {
        if (! config('campaigns.mcp.enabled')) {
            return [SetupCheck::skip('MCP server', 'switched off (campaigns.mcp.enabled).')];
        }

        if (app()->isDownForMaintenance()) {
            return [SetupCheck::skip('MCP server', 'not checked while the app is down for maintenance, which it answers 503 to until php artisan up.')];
        }

        $path = '/'.CampaignsServer::path();
        $response = static::request('POST', $path, server: ['HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json']);
        $status = $response->getStatusCode();

        $lines = [$status === 401
            ? SetupCheck::ok('MCP server', "{$path} answers 401 to a request without a token.")
            : SetupCheck::fail('MCP server', "{$path} answers {$status}".static::location($response).' to a request without a token, rather than 401'.match (true) {
                $status >= 300 && $status < 400 => ': a middleware sends agents to a page (campaigns.mcp.middleware, or the app\'s own).',
                $status === 404 => ': its route is missing (a route list cached while the server was off: run php artisan route:cache again).',
                default => '.',
            })];

        return [...$lines, static::signIn()];
    }

    /**
     * A request through the app's HTTP kernel to a path on the links' base,
     * with everything it changed put back.
     *
     * @param  array<string, string>  $parameters
     * @param  array<string, string>  $server
     */
    public static function request(string $method, string $path, array $parameters = [], array $server = []): Response
    {
        return static::send(static::make($method, $path, $parameters, $server));
    }

    /**
     * A request to a path on the links' base, not yet sent.
     *
     * @param  array<string, string>  $parameters
     * @param  array<string, string>  $server
     */
    public static function make(string $method, string $path, array $parameters = [], array $server = []): Request
    {
        return Request::create(static::origin().'/'.ltrim($path, '/'), $method, $parameters, server: $server);
    }

    /**
     * Sends a request through the app's HTTP kernel, with everything it
     * changed put back.
     */
    public static function send(Request $request): Response
    {
        $app = app();
        $kernel = $app->make(Kernel::class);
        $console = $app->make('request');
        /** @var AuthManager $auth */
        $auth = $app->make('auth');
        $guard = $auth->getDefaultDriver();
        $locale = $app->getLocale();
        // By the manager's drivers rather than the container's resolved
        // flag, which stays set once a store is forgotten.
        $session = $app->resolved('session') && $app->make(SessionManager::class)->getDrivers() !== [];

        try {
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response;
        } finally {
            $app->instance('request', $console);
            Facade::clearResolvedInstance('request');
            $auth->shouldUse($guard);

            if ($app->getLocale() !== $locale) {
                $app->setLocale($locale);
            }

            if (! $session && $app->resolved('session')) {
                $app->forgetInstance('session.store');
                $app->make(SessionManager::class)->forgetDrivers();
            }
        }
    }

    /**
     * The sign-in's documents while it answers; a sign-in registered with no
     * login page to send a person to warns, as the overview's note does.
     */
    protected static function signIn(): SetupCheck
    {
        if (! SignIn::registered()) {
            $missing = SignIn::missing();

            return $missing === null
                ? SetupCheck::warn('sign-in', 'on in the config but missing from the app\'s cached routes: run php artisan route:cache again.')
                : SetupCheck::skip('sign-in', "off: {$missing}.");
        }

        if (SignIn::login() === null) {
            return SetupCheck::warn('sign-in', 'chat apps find no sign-in here, since the app has no login page to send a person to: set campaigns.oauth.login (CAMPAIGNS_OAUTH_LOGIN) to its route name or address.');
        }

        $failed = [];

        foreach ([SignIn::resourceDocument(), SignIn::serverDocument()] as $document) {
            $path = (string) parse_url($document, PHP_URL_PATH);
            $status = static::request('GET', $path, server: ['HTTP_ACCEPT' => 'application/json'])->getStatusCode();

            if ($status !== 200) {
                $failed[] = "{$path} answers {$status}";
            }
        }

        return $failed === []
            ? SetupCheck::ok('sign-in', 'both of its documents answer.')
            : SetupCheck::fail('sign-in', implode('; ', $failed).', rather than 200.');
    }

    /**
     * The links' base's scheme, host and port, which the routes answer on
     * whatever path the base names.
     */
    protected static function origin(): string
    {
        $parts = parse_url(Links::canonicalBase());

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return 'http://localhost';
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * " to <where>" for a redirect, else ''.
     */
    protected static function location(Response $response): string
    {
        $location = $response->headers->get('Location');

        return is_string($location) && $location !== '' ? ' to '.mb_strimwidth((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $location), 0, 200, '...') : '';
    }
}
