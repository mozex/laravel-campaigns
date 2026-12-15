<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\DomainCheck;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Contracts\Drivers\ReceivesWebhooks;
use Mozex\Campaigns\Contracts\Drivers\SetsUpWebhooks;
use Mozex\Campaigns\Fetching\Fetcher;
use Mozex\Campaigns\Fetching\FetchTarget;
use Mozex\Campaigns\Http\Middleware\PageHeaders;
use Mozex\Campaigns\OAuth\SignIn;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Throwable;

/**
 * What campaigns:check --network asks from outside: the package's routes
 * fetched through campaigns.url, as mail apps, the sending service and chat
 * apps reach them, the service's webhooks read through the driver, and the
 * resolver the address checks use. A
 * CDN or firewall in front of the app shows here as an answer that isn't
 * the package's: a challenge (cf-mitigated), a cached copy (cf-cache-status
 * HIT, Age). Only warnings: a network can fail for a moment, and the server
 * may not reach its own public address the way the internet does.
 *
 * The host passes the fetcher's rule first (every address public), so a
 * local or private host is "can't check from here" rather than a request
 * into the server's own network, and each request is pinned to the
 * address checked, with no proxy, no redirect followed, short timeouts and
 * a user agent like a server's rather than a browser's.
 */
class NetworkProbes
{
    public const USER_AGENT = 'laravel-campaigns-check';

    public const CONNECT_TIMEOUT = 5;

    public const TIMEOUT = 10;

    /**
     * A domain kept with broken DNSSEC, so resolvers can be tried on it.
     */
    protected const BROKEN_DNSSEC = 'dnssec-failed.org';

    /**
     * An answer of the package's but for its pages' policy: from outside,
     * the route can't be seen, only the header.
     */
    protected const OTHER_POLICY = 'carries another Content-Security-Policy than the package\'s pages send, which may be the app\'s own middleware replacing it';

    public function __construct(protected Fetcher $fetcher) {}

    /**
     * @return list<SetupCheck>
     */
    public function run(?CampaignDriver $driver, string $name): array
    {
        $base = Links::canonicalBase();

        try {
            $target = $this->fetcher->target($base.'/', httpsOnly: false);
        } catch (CampaignsException $exception) {
            return [SetupCheck::skip('public routes', 'can\'t check from here: '.$exception->getMessage())];
        }

        $lines = [$this->pixel($target, $base)];

        if ($driver !== null) {
            $lines[] = $this->webhookRoute($target, $driver, $name);
        }

        if (Route::has('campaigns.mcp')) {
            $lines[] = $this->server($target);
        }

        if (SignIn::available()) {
            $lines[] = $this->signIn($target);
        }

        return $lines;
    }

    /**
     * Whether every event the driver needs posts to the app's webhook
     * address, read through the driver's own key; a driver that can't list
     * them is skipped, and its refusal (the key unset) is named.
     */
    public function webhooks(?CampaignDriver $driver, string $name): SetupCheck
    {
        $setup = $driver === null ? null : DriverManager::ability($driver, SetsUpWebhooks::class);

        if ($setup === null) {
            return SetupCheck::skip('webhooks', "the \"{$name}\" driver can't list its service's webhooks.");
        }

        $url = WebhookAddress::for($name);

        try {
            $events = $setup->webhooks($url);
        } catch (CampaignsException $exception) {
            return SetupCheck::warn('webhooks', 'not read: '.$exception->getMessage());
        } catch (Throwable $exception) {
            return SetupCheck::warn('webhooks', 'not read: listing them threw '.class_basename($exception).'.');
        }

        $missing = array_keys(array_filter($events, fn (bool $posts): bool => ! $posts));

        return $missing === []
            ? SetupCheck::ok('webhooks', "every event the package needs posts to {$url}.")
            : SetupCheck::warn('webhooks', implode(', ', $missing)." don't post to {$url}: add them with php artisan campaigns:webhooks --create.");
    }

    /**
     * Whether the resolver the address checks use
     * (campaigns.addresses.resolver) can be taken at its word: a domain that
     * has mail servers answers with them, a name nobody registered with
     * none, and a lookup that must fail isn't read as none, which would call
     * domains dead whenever DNS has a bad day. That last one is a domain
     * whose DNSSEC is broken on purpose: a resolver that doesn't check
     * DNSSEC answers its address, which proves nothing either way.
     */
    public function resolver(): SetupCheck
    {
        $item = 'domain lookups';
        $canary = config('campaigns.addresses.canary');
        $canary = is_string($canary) && $canary !== '' ? $canary : 'gmail.com';
        // Another name each time: a resolver remembers the ones it was asked.
        $missing = 'campaigns-check-'.strtolower(Str::random(20)).'.com';

        try {
            $resolver = app(Resolver::class);

            if (! app(DomainCheck::class)->canaryAnswers()) {
                return SetupCheck::warn($item, "no mail servers came back for {$canary}, which has some, so the address checks judge no domain from here: this server's resolver is down, slow or kept from asking.");
            }

            $unregistered = $resolver->mx([$missing])[$missing];
            $broken = $resolver->addresses([static::BROKEN_DNSSEC])[static::BROKEN_DNSSEC];
        } catch (CampaignsException $exception) {
            return SetupCheck::warn($item, $exception->getMessage());
        } catch (Throwable $exception) {
            return SetupCheck::warn($item, 'not checked: asking the resolver threw '.class_basename($exception).'.');
        }

        return match (true) {
            $unregistered->records !== null && ! $unregistered->isNone() => SetupCheck::warn($item, 'the resolver gives mail servers for a name nobody registered, so it can\'t tell a domain that is gone: point this server at another resolver, or set campaigns.addresses.resolver to "https".'),
            $broken->isNone() => SetupCheck::warn($item, 'the resolver answers "no such records" where the lookup failed ('.static::BROKEN_DNSSEC.', whose DNSSEC is broken), so a working domain could look dead on a bad day: point this server at another resolver, or set campaigns.addresses.resolver to "https".'),
            $unregistered->isUnknown() => SetupCheck::warn($item, 'the resolver couldn\'t tell that a name nobody registered doesn\'t exist, so the address checks will find few dead domains from here.'),
            $broken->isUnknown() => SetupCheck::ok($item, "{$canary} answers with its mail servers, a name nobody registered with none, and a lookup that fails isn't read as none."),
            default => SetupCheck::ok($item, "{$canary} answers with its mail servers and a name nobody registered with none. This resolver doesn't check DNSSEC, so how it reports a failed lookup can't be seen here."),
        };
    }

    /**
     * The open pixel twice at one address: the package's image both times,
     * never stored, the second fetched from the app rather than a cache.
     */
    protected function pixel(FetchTarget $target, string $base): SetupCheck
    {
        $url = $base.'/campaigns/o/'.Str::random(40);

        foreach ([1, 2] as $fetch) {
            // A second apart, so a cache's Age on the second answer counts
            // whole seconds since it kept the first.
            if ($fetch === 2) {
                Sleep::for(1)->second();
            }

            $response = $this->send($target, 'GET', $url);

            if ($response === null) {
                return SetupCheck::warn('open pixel', "{$url} couldn't be reached.");
            }

            $problem = match (true) {
                $response->status() !== 200 || ! str_starts_with(strtolower($response->header('Content-Type')), 'image/gif') => "answered {$response->status()}, not the package's image",
                ! $this->packages($response) => static::OTHER_POLICY,
                ! str_contains(strtolower($response->header('Cache-Control')), 'no-store') => "lost the package's Cache-Control: no-store",
                $fetch === 2 && $this->cached($response) !== null => 'came from a cache',
                default => null,
            };

            if ($problem === static::OTHER_POLICY) {
                return SetupCheck::warn('open pixel', "fetch {$fetch} of {$url} {$problem}: leave the header alone under /campaigns/*.");
            }

            if ($problem !== null) {
                return SetupCheck::warn('open pixel', "fetch {$fetch} of {$url} {$problem}".$this->because($response).': let /campaigns/* through your CDN or firewall uncached and unchallenged.');
            }
        }

        return SetupCheck::ok('open pixel', 'fetched twice from outside, uncached both times.');
    }

    /**
     * An empty post to the active driver's webhook address, which the
     * package refuses with 406 (unsigned), never a CDN's challenge. Skipped
     * for a driver that takes no webhooks, and while its webhook key is
     * unset: the route would only answer 500, and mark a refused post the
     * overview would then report as the service's.
     */
    protected function webhookRoute(FetchTarget $target, CampaignDriver $driver, string $name): SetupCheck
    {
        $missing = DriverManager::missingSetup($driver, ReceivesWebhooks::class);

        if ($missing !== null) {
            return SetupCheck::skip('webhook route', "not checked until {$missing}.");
        }

        if (DriverManager::ability($driver, ReceivesWebhooks::class) === null) {
            return SetupCheck::skip('webhook route', "the \"{$name}\" driver takes no webhooks.");
        }

        $url = WebhookAddress::for($name);
        $response = $this->send($target, 'POST', $url);

        if ($response === null) {
            return SetupCheck::warn('webhook route', "{$url} couldn't be reached.");
        }

        $status = $response->status();

        if ($status === 406 && $this->packages($response)) {
            return SetupCheck::ok('webhook route', "{$url} reaches the package, which refused an unsigned post as it should.");
        }

        if ($status === 500 && $this->packages($response)) {
            return SetupCheck::warn('webhook route', "{$url}: the app answered 500 to an empty post: the web server can't verify the driver's webhooks (its key unset there, or the driver failing); compare its config with this one's.");
        }

        if ($status === 406) {
            return SetupCheck::warn('webhook route', "an empty post to {$url} answered 406 but ".static::OTHER_POLICY.'.');
        }

        return SetupCheck::warn('webhook route', "an empty post to {$url} answered {$response->status()}".$this->because($response).", not the package's 406: let POST /campaigns/webhooks/* through without a browser or bot check.");
    }

    /**
     * The MCP server's address answering 401 to a request without a token.
     */
    protected function server(FetchTarget $target): SetupCheck
    {
        $url = (string) Links::mcpServer();
        $response = $this->send($target, 'POST', $url, ['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json']);

        if ($response === null) {
            return SetupCheck::warn('public MCP server', "{$url} couldn't be reached.");
        }

        return $response->status() === 401
            ? SetupCheck::ok('public MCP server', "{$url} answers 401 to a request without a token.")
            : SetupCheck::warn('public MCP server', "{$url} answered {$response->status()}".$this->because($response).' to a request without a token, rather than 401: let the server\'s path through without a browser or bot check.');
    }

    /**
     * The sign-in's two documents, and its token endpoint answering an
     * empty post with its own JSON error.
     */
    protected function signIn(FetchTarget $target): SetupCheck
    {
        $problems = [];

        foreach ([SignIn::resourceDocument(), SignIn::serverDocument()] as $url) {
            $response = $this->send($target, 'GET', $url, ['Accept' => 'application/json']);

            if ($response === null) {
                $problems[] = "{$url} couldn't be reached";
            } elseif ($response->status() !== 200 || ! is_array(json_decode($response->body(), true))) {
                $problems[] = "{$url} answered {$response->status()}".$this->because($response).', not its JSON';
            }
        }

        $url = SignIn::endpoint('token');
        $response = $this->send($target, 'POST', $url, ['Accept' => 'application/json']);
        $answer = $response === null ? null : json_decode($response->body(), true);

        if ($response === null) {
            $problems[] = "{$url} couldn't be reached";
        } elseif ($response->status() < 400 || $response->status() >= 500 || ! is_array($answer) || ! is_string($answer['error'] ?? null)) {
            $problems[] = "an empty post to {$url} answered {$response->status()}".$this->because($response).", not the sign-in's JSON error";
        }

        return $problems === []
            ? SetupCheck::ok('public sign-in', 'its documents and token endpoint answer from outside.')
            : SetupCheck::warn('public sign-in', implode('; ', $problems).': let the server\'s path and /.well-known/oauth-* through without a browser or bot check.');
    }

    /**
     * One request to the checked address, or null when it couldn't be made.
     *
     * @param  array<string, string>  $headers
     */
    protected function send(FetchTarget $target, string $method, string $url, array $headers = []): ?Response
    {
        try {
            return Http::withOptions([
                'allow_redirects' => false,
                'connect_timeout' => static::CONNECT_TIMEOUT,
                'timeout' => static::TIMEOUT,
                // No proxy, whatever the environment says: one would resolve
                // the host itself, past the address checked.
                'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => [$target->resolveEntry()]],
            ])
                ->withUserAgent(static::USER_AGENT)
                ->withHeaders($headers)
                ->send($method, $this->fetcher->addressOf($url, $target));
        } catch (ConnectionException) {
            return null;
        }
    }

    /**
     * Whether the package answered: its pages' policy is on everything it
     * serves under /campaigns/.
     */
    protected function packages(Response $response): bool
    {
        return $response->header('Content-Security-Policy') === PageHeaders::POLICY;
    }

    /**
     * What says a CDN answered or kept the answer, or null.
     */
    protected function seen(Response $response): ?string
    {
        $mitigated = $response->header('cf-mitigated');

        if ($mitigated !== '') {
            return 'cf-mitigated: '.static::shown($mitigated);
        }

        return $this->cached($response);
    }

    /**
     * What says the answer came from a cache, or null.
     */
    protected function cached(Response $response): ?string
    {
        if (strcasecmp(trim($response->header('cf-cache-status')), 'HIT') === 0) {
            return 'cf-cache-status: HIT';
        }

        // Varnish and Fastly send Age: 0 on a pass or a miss.
        $age = trim($response->header('Age'));

        return preg_match('/\A\d+\z/', $age) === 1 && (int) $age >= 1 ? 'Age: '.static::shown($age) : null;
    }

    /**
     * " (<what a CDN left>)" for an answer that names one, else ''.
     */
    protected function because(Response $response): string
    {
        $seen = $this->seen($response);

        return $seen === null ? '' : " ({$seen})";
    }

    /**
     * A header's value as printed: no control characters, cut short.
     */
    protected static function shown(string $value): string
    {
        return mb_strimwidth(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value)), 0, 60, '...');
    }
}
