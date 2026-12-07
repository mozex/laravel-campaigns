<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Mozex\Campaigns\Contracts\HasCampaignRights;
use Mozex\Campaigns\Http\Controllers\OAuth\AuthorizationController;
use Mozex\Campaigns\Http\Controllers\OAuth\DiscoveryController;
use Mozex\Campaigns\Http\Controllers\OAuth\RegistrationController;
use Mozex\Campaigns\Http\Controllers\OAuth\RevocationController;
use Mozex\Campaigns\Http\Controllers\OAuth\TokenController;
use Mozex\Campaigns\Http\Middleware\AuthenticateAgent;
use Mozex\Campaigns\Http\Middleware\OAuthEndpoint;
use Mozex\Campaigns\Http\Middleware\PageHeaders;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\Support\Docs;
use Mozex\Campaigns\Support\Links;
use Throwable;

/**
 * The package's own OAuth sign-in for chat apps (claude.ai, Claude's apps,
 * ChatGPT, Claude Code): a person signs in with their account of the app and
 * approves the connection; their model's campaignRights() decide the rest.
 * It serves only the campaigns server, and its tokens open nothing else.
 *
 * Whether it is on is decided when routes are registered (missing()), so a
 * cached route list keeps the state it was cached with; at request time the
 * resource document's route says whether it was, and the app's login page
 * must resolve (login()), since a provider's boot() or routes/web.php adds
 * it after the package's routes. Every address it gives is built on the
 * links' base, never on the request's host or route(): R, the resource, is
 * that base and the server's path; I, the issuer, is R/oauth.
 */
class SignIn
{
    /** What a connection may do: use the campaigns server, as its rights allow. */
    public const SCOPE = 'campaigns';

    /** Asked for by clients that want a refresh token; every client gets one. */
    public const OFFLINE_SCOPE = 'offline_access';

    /** The route whose presence means the sign-in was on when routes were registered. */
    public const RESOURCE_ROUTE = 'campaigns.oauth.resource';

    /**
     * Why the sign-in is off by the config, or null when it is on: the first
     * of its conditions that doesn't hold, in words. campaigns.oauth.enabled
     * false turns it off; null and true turn it on where the rest hold.
     */
    public static function missing(): ?string
    {
        if (! config('campaigns.mcp.enabled')) {
            return 'the MCP server is switched off (campaigns.mcp.enabled)';
        }

        if (static::setting() === false) {
            return 'it is switched off (campaigns.oauth.enabled)';
        }

        if (! in_array('campaigns', AuthenticateAgent::guards(), true)) {
            return 'campaigns.mcp.guards doesn\'t list campaigns, the guard that reads the sign-in\'s tokens';
        }

        $settings = static::guardSettings();

        if ($settings === null) {
            return 'its guard (campaigns.oauth.guard) isn\'t one of the app\'s guards';
        }

        if (($settings['driver'] ?? null) !== 'session') {
            return 'its guard (campaigns.oauth.guard) isn\'t session-based, which signing in on a web page needs';
        }

        $model = static::model();

        if ($model === null) {
            return 'its guard\'s user provider isn\'t Eloquent';
        }

        if (! is_a($model, HasCampaignRights::class, true)) {
            return 'the user model doesn\'t implement HasCampaignRights, which says who may use the campaigns server';
        }

        $base = parse_url(Links::canonicalBase());

        if ($base === false || ($base['scheme'] ?? null) !== 'https' || ! isset($base['host']) || ($base['path'] ?? '') !== '') {
            return 'the links\' base (campaigns.url, else APP_URL) isn\'t an https address with no path';
        }

        return null;
    }

    /**
     * The guard people sign in with (campaigns.oauth.guard, filled from the
     * app's default guard at registration).
     */
    public static function guard(): string
    {
        return (string) config('campaigns.oauth.guard');
    }

    /**
     * The person signed in to the sign-in guard on this request, or null.
     */
    public static function user(): ?Authenticatable
    {
        return static::guardSettings() === null ? null : Auth::guard(static::guard())->user();
    }

    /**
     * The user model of the sign-in guard's Eloquent provider, or null when
     * its provider isn't Eloquent.
     */
    public static function model(): ?string
    {
        $provider = static::guardSettings()['provider'] ?? null;

        /** @var array<string, mixed> $providers */
        $providers = (array) config('auth.providers', []);
        $settings = is_string($provider) ? ($providers[$provider] ?? null) : null;
        $model = is_array($settings) && ($settings['driver'] ?? null) === 'eloquent' ? ($settings['model'] ?? null) : null;

        return is_string($model) && $model !== '' ? $model : null;
    }

    /**
     * Whether an address names R as a client may write it: the scheme and
     * host in any case, the default port and one trailing slash allowed.
     */
    public static function isResource(string $value): bool
    {
        $parts = parse_url($value);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $port = $port === null || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80) ? '' : ':'.$port;
        $path = $parts['path'] ?? '';

        return $scheme.'://'.strtolower($parts['host']).$port.(str_ends_with($path, '/') ? substr($path, 0, -1) : $path) === static::resource();
    }

    /**
     * campaigns.oauth.enabled: true, false or null (decide by the app).
     */
    public static function setting(): ?bool
    {
        $value = config('campaigns.oauth.enabled');

        if ($value === null || $value === '' || is_bool($value)) {
            return $value === '' ? null : $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /**
     * Whether the sign-in's routes were registered: what the 401 and the
     * server's route follow, so they never disagree with the documents.
     */
    public static function registered(): bool
    {
        return Route::has(static::RESOURCE_ROUTE);
    }

    /**
     * Whether the sign-in answers now: its routes were registered and the
     * app's login page resolves.
     */
    public static function available(): bool
    {
        return static::registered() && static::login() !== null;
    }

    /**
     * The app's login page (campaigns.oauth.login: a route name or an
     * address; else the route named login), or null when there is none. A
     * route bound to a host of its own (a panel on its own subdomain) keeps
     * that host.
     */
    public static function login(): ?string
    {
        $login = config('campaigns.oauth.login');
        $login = is_string($login) && trim($login) !== '' ? trim($login) : null;

        if ($login !== null && preg_match('#\Ahttps?://#i', $login) === 1) {
            return $login;
        }

        if ($login !== null && str_starts_with($login, '/')) {
            return Links::canonicalBase().$login;
        }

        $name = $login ?? 'login';

        try {
            if (! Route::has($name)) {
                return null;
            }

            // A host of its own as the route's address fills it, its
            // placeholders from URL::defaults() included.
            $host = Route::getRoutes()->getByName($name)?->getDomain() ? parse_url(route($name), PHP_URL_HOST) : null;

            return (is_string($host) && $host !== '' ? 'https://'.$host : Links::canonicalBase()).route($name, [], false);
        } catch (Throwable) {
            // A route that needs parameters can't be the login page.
            return null;
        }
    }

    /**
     * The overview's line about the sign-in: where people connect while it
     * answers, else why chat apps find nothing here. Null when it isn't
     * switched on by name and the app signs people in through a guard of
     * its own (campaigns.mcp.guards).
     */
    public static function note(): ?string
    {
        $apps = 'Chat apps (claude.ai, Claude\'s apps, ChatGPT, Claude Code)';

        if (static::registered()) {
            return static::login() === null
                ? "{$apps} find no sign-in here: the app has no login page to send a person to. Set campaigns.oauth.login (CAMPAIGNS_OAUTH_LOGIN) to its route name or address.".Docs::see(Docs::AGENTS)
                : "{$apps} connect at ".static::resource().': a person signs in with their account of this app, whose campaignRights() decide what the connection may do.';
        }

        $missing = static::missing();

        if ($missing === null) {
            return 'The sign-in for chat apps is on in the config but not in the app\'s cached routes: run php artisan route:cache again.';
        }

        if (static::setting() === true) {
            return "The sign-in for chat apps is switched on (campaigns.oauth.enabled) but can't run: {$missing}.".Docs::see(Docs::AGENTS);
        }

        if (array_diff(AuthenticateAgent::guards(), ['campaigns']) !== []) {
            return null;
        }

        return "{$apps} can't sign in here: {$missing}, so only the package's tokens sign in.".Docs::see(Docs::AGENTS);
    }

    /**
     * R: what a person enters in a chat app.
     */
    public static function resource(): string
    {
        return Links::canonicalBase().'/'.CampaignsServer::path();
    }

    /**
     * I: the authorization server's identifier.
     */
    public static function issuer(): string
    {
        return static::resource().'/oauth';
    }

    /**
     * One of the issuer's endpoints: register, authorize, token or revoke.
     */
    public static function endpoint(string $name): string
    {
        return static::issuer().'/'.$name;
    }

    /**
     * The protected resource document, at the specification's default place for R.
     */
    public static function resourceDocument(): string
    {
        return Links::canonicalBase().'/'.static::resourceDocumentPath();
    }

    /**
     * The authorization server document, at I's path-inserted RFC 8414 address.
     */
    public static function serverDocument(): string
    {
        return Links::canonicalBase().'/'.static::serverDocumentPath();
    }

    /**
     * The 401's WWW-Authenticate value while the sign-in is on, or null when
     * it was off at registration (laravel/mcp's header then stands). With no
     * login page there is nothing to sign in to, so no document is named.
     */
    public static function challenge(bool $tokenSent): ?string
    {
        if (! static::registered()) {
            return null;
        }

        if (static::login() === null) {
            return 'Bearer realm="mcp", error="invalid_token"';
        }

        return 'Bearer resource_metadata="'.static::resourceDocument().'", scope="'.static::SCOPE.'"'
            .($tokenSent ? ', error="invalid_token"' : '');
    }

    /**
     * The sign-in's routes while it is on. Controllers only: route:cache
     * drops a closure route's override.
     */
    public static function routes(): void
    {
        if (static::missing() !== null) {
            return;
        }

        $path = CampaignsServer::path();

        Route::middleware(OAuthEndpoint::class.':cors')->group(function () use ($path): void {
            Route::match(['GET', 'OPTIONS'], static::resourceDocumentPath(), [DiscoveryController::class, 'resource'])
                ->name(static::RESOURCE_ROUTE);

            Route::match(['GET', 'OPTIONS'], static::serverDocumentPath(), [DiscoveryController::class, 'server'])
                ->name('campaigns.oauth.server');

            Route::match(['POST', 'OPTIONS'], "{$path}/oauth/register", RegistrationController::class)
                ->name('campaigns.oauth.register');

            Route::match(['POST', 'OPTIONS'], "{$path}/oauth/token", TokenController::class)
                ->name('campaigns.oauth.token');
        });

        Route::post("{$path}/oauth/revoke", RevocationController::class)
            ->middleware(OAuthEndpoint::class)
            ->name('campaigns.oauth.revoke');

        // The one page of the package's that needs the person's session: they
        // sign in with their account of the app, and approving posts a CSRF
        // token. Its policy is set outside the app's web middleware, so
        // nothing there can leave a form-action that blocks the redirect.
        Route::middleware([PageHeaders::class, OAuthEndpoint::class.':page', 'web'])->group(function () use ($path): void {
            Route::get("{$path}/oauth/authorize", [AuthorizationController::class, 'show'])
                ->name('campaigns.oauth.authorize');

            Route::post("{$path}/oauth/authorize", [AuthorizationController::class, 'decide'])
                ->name('campaigns.oauth.decide');
        });
    }

    /**
     * campaigns.cache_store, a store the app's deploys don't flush, so a
     * release can't reset a cap or drop the documents kept.
     */
    public static function cache(): Repository
    {
        $store = config('campaigns.cache_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    public static function limiter(): RateLimiter
    {
        return new RateLimiter(static::cache());
    }

    /**
     * The sign-in guard's entry in auth.guards, or null when it has none.
     *
     * @return ?array<array-key, mixed>
     */
    protected static function guardSettings(): ?array
    {
        /** @var array<string, mixed> $guards */
        $guards = (array) config('auth.guards', []);
        $settings = $guards[static::guard()] ?? null;

        return is_array($settings) ? $settings : null;
    }

    protected static function resourceDocumentPath(): string
    {
        return '.well-known/oauth-protected-resource/'.CampaignsServer::path();
    }

    protected static function serverDocumentPath(): string
    {
        return '.well-known/oauth-authorization-server/'.CampaignsServer::path().'/oauth';
    }
}
