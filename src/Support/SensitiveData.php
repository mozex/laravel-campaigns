<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\Postmaster\Postmaster;
use Mozex\Campaigns\Postmaster\ServiceAccount;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Throwable;

/**
 * What an error tracker must never see of the package. Trackers record
 * request paths, queries, bodies and headers, the requests the app makes
 * and the command line, and the package's carry link tokens, signatures,
 * the sign-in's secrets, people's addresses and the provider's keys. No
 * tracker can be told which body field is a secret on which route, so the
 * package describes its own here for a tracker's integration to read, and
 * censors with the same rules (url(), headers(), body(), parameters(),
 * commandLine()), which Support\Flare\CensorSensitiveData applies to
 * Flare's reports and spans. Nothing registers itself: the app switches a
 * tracker's integration on.
 *
 * A rule names a request by its path: a regex matched from a path
 * segment's start anywhere in the text, so a path, a whole address and a
 * span's name all match, read before and after its percent-encoding is
 * decoded (Laravel routes the decoded path). A request the app makes is
 * named by its host too. A named group "secret" in the path is the part
 * censored there. The rule's lists are what to censor in that request:
 * query parameters, headers, body fields by their dotted path from the
 * body's root (WHOLE for all of it), the answer's headers and body
 * fields, and the route parameters holding the path's secret. A body
 * field is never matched by its name at any depth, as trackers' own lists
 * do, since a name like "code" or "token" is the app's own field elsewhere.
 *
 * The sending drivers' own (their webhooks' fields and headers, the lookups
 * on their APIs) come from each built-in driver's static sensitiveData(),
 * read through DriverManager's class map whether or not the driver is
 * configured, so a driver the app switched away from is still covered
 * while its late webhooks arrive, and from driver() for an app's own. A
 * webhook of a driver nobody described loses its whole body. Nothing here
 * builds a driver, reads the database or throws: a value that can't be
 * censored is censored whole.
 *
 * @phpstan-type Rule array{routes: list<string>, host: ?string, path: ?string, parameters: list<string>, query: list<string>, headers: list<string>, body: list<string>, response_headers: list<string>, response_body: list<string>}
 * @phpstan-type DriverData array{webhook: array{body: list<string>, headers: list<string>}, outgoing: list<Rule>}
 */
class SensitiveData
{
    /**
     * What a censored value becomes.
     */
    public const CENSORED = '[censored]';

    /**
     * A body field list holding this censors the whole body.
     */
    public const WHOLE = '*';

    /**
     * The package's commands whose options carry personal data, with those
     * options: the provider-suppressions import takes one address to try.
     */
    protected const COMMANDS = [
        'campaigns:import-provider-suppressions' => ['email'],
    ];

    /**
     * What apps registered for their own drivers, by name.
     *
     * @var array<string, DriverData>
     */
    protected static array $drivers = [];

    /**
     * The rules last built, for the MCP server path and the resolvers they
     * were built on, so a trace's spans don't each build them again.
     *
     * @var array{path: string, resolvers: list<string>, requests: list<Rule>, outgoing: list<Rule>}|null
     */
    protected static ?array $built = null;

    /**
     * The names of the package's routes whose requests or answers carry a
     * secret or personal data.
     *
     * @return list<string>
     */
    public static function routes(): array
    {
        $names = [];

        foreach (static::requests() as $rule) {
            array_push($names, ...$rule['routes']);
        }

        return array_values(array_unique($names));
    }

    /**
     * The rules for the requests the app answers: the pages' and tracking
     * links' tokens, the signed links' signatures, the drivers' webhooks,
     * and the MCP server's tool arguments, uploads and sign-in secrets,
     * under its path (campaigns.mcp.path).
     *
     * @return list<Rule>
     */
    public static function requests(): array
    {
        return static::built()['requests'];
    }

    /**
     * The rules for the requests the app makes: each driver's own lookups
     * and keys, the Gmail reading's token and access token, and the domains
     * the address checks look up over HTTPS.
     *
     * @return list<Rule>
     */
    public static function outgoing(): array
    {
        return static::built()['outgoing'];
    }

    /**
     * The package's commands with the options whose values carry personal
     * data.
     *
     * @return array<string, list<string>>
     */
    public static function commands(): array
    {
        return static::COMMANDS;
    }

    /**
     * Adds what an app's own driver's traffic carries, called from a
     * service provider's boot(), once per driver: its webhook's body fields
     * (by dotted path, WHOLE for all of it) and headers, and rules for the
     * requests it makes, each naming its host by a regex and optionally its
     * path (a named group "secret" censored), with the query parameters,
     * headers and body fields to censor, in the shape the built-in drivers'
     * sensitiveData() gives: ['webhook' => ['body' => [...], 'headers' =>
     * [...]], 'outgoing' => [['host' => ..., 'path' => ..., 'query' =>
     * [...], 'headers' => [...], 'body' => [...], 'response_headers' =>
     * [...], 'response_body' => [...]], ...]]. A second call for the same
     * name replaces the first; a built-in driver's own stay.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws CampaignsException for a name no driver can have, or a host or path that isn't a valid regex
     */
    public static function driver(string $name, array $data): void
    {
        if ($name === DriverManager::RESERVED) {
            throw CampaignsException::reservedDriverName($name);
        }

        if (preg_match('/\A'.DriverManager::NAME_PATTERN.'\z/', $name) !== 1) {
            throw CampaignsException::invalidDriverName($name, DriverManager::NAME_PATTERN);
        }

        foreach (is_array($data['outgoing'] ?? null) ? $data['outgoing'] : [] as $rule) {
            $host = is_array($rule) ? ($rule['host'] ?? null) : null;
            $path = is_array($rule) ? ($rule['path'] ?? null) : null;

            if (! is_string($host) || ! static::compiles($host) || ($path !== null && (! is_string($path) || ! static::compiles($path)))) {
                throw new CampaignsException("Each outgoing rule of the {$name} driver's sensitive data needs its host, and any path, as a valid regex, such as '#^api\\.example\\.com$#i'.");
            }
        }

        static::$drivers[$name] = static::driverData($data);
        static::$built = null;
    }

    /**
     * An address or a path (or any text holding one, such as a span's
     * name) with the secrets in its path and query censored: the package's
     * own pages and links on any host, and the requests the app makes by
     * their host.
     */
    public static function url(string $url): string
    {
        try {
            [$prefix, $host, $path, $query, $fragment] = static::parts($url);
            $rules = static::rulesFor($host, $path);
            $path = static::censorPath($rules, $path);
            $names = static::listed($rules, 'query');

            if ($query !== null && $names !== []) {
                $query = static::censorQuery($names, $query);
            }

            return $prefix.$path.($query === null ? '' : '?'.$query).($fragment === null ? '' : '#'.$fragment);
        } catch (Throwable) {
            return static::CENSORED;
        }
    }

    /**
     * A query string (without its "?") with the parameters the rules for
     * the request's address or path name censored, for a tracker that
     * keeps the query apart from the address.
     */
    public static function query(string $url, string $query): string
    {
        try {
            $names = static::listed(static::matching($url), 'query');

            return $names === [] ? $query : static::censorQuery($names, $query);
        } catch (Throwable) {
            return static::CENSORED;
        }
    }

    /**
     * A request's headers, or with $response its answer's, with those the
     * rules for its address (or path) name censored. Names compare as
     * trackers write them: in any case, "_" for "-".
     *
     * @param  array<array-key, mixed>  $headers
     * @return array<array-key, mixed>
     */
    public static function headers(string $url, array $headers, bool $response = false): array
    {
        try {
            $names = array_map(static::headerName(...), static::listed(static::matching($url), $response ? 'response_headers' : 'headers'));

            if ($names === []) {
                return $headers;
            }

            foreach ($headers as $key => $value) {
                if (in_array(static::headerName((string) $key), $names, true)) {
                    $headers[$key] = static::censored($value);
                }
            }

            return $headers;
        } catch (Throwable) {
            return array_map(static::censored(...), $headers);
        }
    }

    /**
     * A request's body, or with $response its answer's, with the fields the
     * rules for its address (or path) name censored, by their path from the
     * body's root. A request body loses the rules' query parameters at its
     * root too, since trackers (Flare among them) merge the query into it.
     * A JSON string is censored as its fields; any other string that a
     * field rule covers goes whole.
     */
    public static function body(string $url, mixed $body, bool $response = false): mixed
    {
        try {
            $rules = static::matching($url);
            $fields = static::listed($rules, $response ? 'response_body' : 'body');
            $query = $response ? [] : static::listed($rules, 'query');

            if (($fields === [] && $query === []) || $body === null || $body === '' || $body === []) {
                return $body;
            }

            if (in_array(static::WHOLE, $fields, true)) {
                return static::CENSORED;
            }

            if (is_string($body)) {
                $decoded = json_decode($body, true);

                if (! is_array($decoded)) {
                    return $fields === [] ? $body : static::CENSORED;
                }

                $encoded = json_encode(static::censorFields($decoded, $fields, $query));

                return $encoded === false ? static::CENSORED : $encoded;
            }

            return is_array($body) ? static::censorFields($body, $fields, $query) : static::CENSORED;
        } catch (Throwable) {
            return static::CENSORED;
        }
    }

    /**
     * A matched route's parameters with those holding its secret censored
     * (the page token), as trackers record them beside the path.
     *
     * @param  array<array-key, mixed>  $parameters
     * @return array<array-key, mixed>
     */
    public static function parameters(?string $route, array $parameters): array
    {
        if ($route === null) {
            return $parameters;
        }

        try {
            $names = [];

            foreach (static::requests() as $rule) {
                if (in_array($route, $rule['routes'], true)) {
                    array_push($names, ...$rule['parameters']);
                }
            }

            foreach ($parameters as $key => $value) {
                if (in_array(strtolower((string) $key), $names, true)) {
                    $parameters[$key] = static::CENSORED;
                }
            }

            return $parameters;
        } catch (Throwable) {
            return array_map(static::censored(...), $parameters);
        }
    }

    /**
     * A command line, as a list of arguments (PHP's argv, a tracker's) or
     * as one string, with the values of the package's options that carry
     * personal data censored (--email=<address> and --email <address>). A
     * line naming none of those commands, by name or by an abbreviation
     * Symfony's console would take, is left as it is; $command names the
     * command when a tracker keeps it apart from the arguments.
     *
     * @param  list<mixed>|string  $line
     * @return list<mixed>|string
     */
    public static function commandLine(array|string $line, ?string $command = null): array|string
    {
        try {
            $options = static::optionsFor([...(is_string($line) ? (preg_split('/\s+/', trim($line)) ?: []) : $line), $command]);

            if ($options === []) {
                return $line;
            }

            if (is_string($line)) {
                $names = implode('|', array_map(fn (string $option): string => preg_quote($option, '/'), $options));

                return preg_replace('/(?<!\S)(--(?:'.$names.'))(=|\s+)(?:"[^"]*"|\'[^\']*\'|\S+)/i', '$1$2'.static::CENSORED, $line) ?? static::CENSORED;
            }

            $next = false;

            foreach ($line as $index => $argument) {
                if (! is_string($argument)) {
                    $next = false;

                    continue;
                }

                if ($next) {
                    $line[$index] = static::CENSORED;
                    $next = false;

                    continue;
                }

                foreach ($options as $option) {
                    if (strcasecmp($argument, '--'.$option) === 0) {
                        $next = true;
                    } elseif (stripos($argument, '--'.$option.'=') === 0) {
                        $line[$index] = substr($argument, 0, strlen($option) + 3).static::CENSORED;
                    }
                }
            }

            return $line;
        } catch (Throwable) {
            return is_string($line) ? static::CENSORED : [static::CENSORED];
        }
    }

    /**
     * Both lists of rules, built once per MCP server path, resolvers and
     * driver registration.
     *
     * @return array{path: string, resolvers: list<string>, requests: list<Rule>, outgoing: list<Rule>}
     */
    protected static function built(): array
    {
        $path = static::serverPath();

        $resolvers = static::resolverHosts();

        if (static::$built !== null && static::$built['path'] === $path && static::$built['resolvers'] === $resolvers) {
            return static::$built;
        }

        $drivers = static::drivers();

        return static::$built = [
            'path' => $path,
            'resolvers' => $resolvers,
            'requests' => static::requestRules($path, $drivers),
            'outgoing' => static::outgoingRules($drivers, $resolvers),
        ];
    }

    /**
     * @param  array<string, DriverData>  $drivers
     * @return list<Rule>
     */
    protected static function requestRules(string $path, array $drivers): array
    {
        $server = preg_quote($path, '#');

        $rules = [
            // The link token opens one person's unsubscribe page, confirms
            // their subscription, shows their email, or records their open.
            static::rule(
                routes: ['campaigns.unsubscribe', 'campaigns.unsubscribe.submit', 'campaigns.resubscribe', 'campaigns.confirm', 'campaigns.confirm.submit', 'campaigns.web-version', 'campaigns.open'],
                path: static::at('campaigns/[ucvo]/(?<secret>[^/]+)'),
                parameters: ['token'],
            ),
            // A tracked link's key and token, whatever segments follow.
            static::rule(
                routes: ['campaigns.click'],
                path: static::at('campaigns/l/(?<secret>.+)'),
                parameters: ['key', 'token'],
            ),
            // The signature is a signed link's only authorization.
            static::rule(routes: ['campaigns.preview'], path: static::at('campaigns/preview/'), query: ['signature']),
        ];

        foreach ($drivers as $name => $data) {
            $rules[] = static::rule(
                routes: ['campaigns.webhooks'],
                path: static::at('campaigns/webhooks/'.preg_quote($name, '#').'/?$'),
                headers: $data['webhook']['headers'],
                body: $data['webhook']['body'],
            );
        }

        // A driver nobody described: a webhook names the person it is about.
        $described = $drivers === [] ? '' : '(?!(?:'.implode('|', array_map(fn (string $name): string => preg_quote($name, '#'), array_keys($drivers))).')/?$)';

        $rules[] = static::rule(
            routes: ['campaigns.webhooks'],
            path: static::at('campaigns/webhooks/'.$described.'[^/]+/?$'),
            headers: ['Authorization', 'X-Campaigns-Webhook-Key'],
            body: [static::WHOLE],
        );

        return [
            ...$rules,
            // An MCP token or a sign-in's bearer, and the arguments of tool
            // calls: addresses an agent adds, blocks or looks up.
            static::rule(routes: ['campaigns.mcp'], path: static::at($server.'/?$'), headers: ['Authorization'], body: ['params.arguments']),
            // An unsent email or a list of contacts.
            static::rule(routes: ['campaigns.mcp.upload'], path: static::at($server.'/uploads/'), query: ['signature'], body: [static::WHOLE]),
            static::rule(routes: ['campaigns.mcp.download'], path: static::at($server.'/downloads/'), query: ['signature']),
            // A sign-in's code and verifier, and the connection's tokens.
            static::rule(
                routes: ['campaigns.oauth.token'],
                path: static::at($server.'/oauth/token/?$'),
                body: ['code', 'code_verifier', 'refresh_token'],
                responseBody: ['access_token', 'refresh_token'],
            ),
            static::rule(routes: ['campaigns.oauth.revoke'], path: static::at($server.'/oauth/revoke/?$'), body: ['token']),
            // A person's approval, good once, and the redirect carrying the
            // authorization code back to the chat app.
            static::rule(
                routes: ['campaigns.oauth.authorize', 'campaigns.oauth.decide'],
                path: static::at($server.'/oauth/authorize/?$'),
                body: ['approval'],
                responseHeaders: ['Location'],
            ),
        ];
    }

    /**
     * @param  array<string, DriverData>  $drivers
     * @param  list<string>  $resolvers
     * @return list<Rule>
     */
    protected static function outgoingRules(array $drivers, array $resolvers): array
    {
        $rules = [];

        foreach ($drivers as $data) {
            array_push($rules, ...$data['outgoing']);
        }

        // The Gmail reading: the access token on its reads, and the token
        // request's signed assertion and the access token it buys, each good
        // for an hour.
        $api = (string) parse_url(Postmaster::API, PHP_URL_HOST);
        $token = (string) parse_url(ServiceAccount::TOKEN_URL, PHP_URL_HOST);
        $tokenPath = (string) parse_url(ServiceAccount::TOKEN_URL, PHP_URL_PATH);

        $rules[] = static::rule(host: '#^'.preg_quote($api, '#').'$#i', headers: ['Authorization']);
        $rules[] = static::rule(host: '#^'.preg_quote($token, '#').'$#i', path: '#^'.preg_quote($tokenPath, '#').'/?$#i', body: ['assertion'], responseBody: ['access_token']);

        // The address checks' lookups over HTTPS: a family's or a one-person
        // company's domain names its person, and the answer repeats it.
        foreach ($resolvers as $host) {
            $rules[] = static::rule(host: '#^'.preg_quote($host, '#').'$#i', query: ['name'], responseBody: [static::WHOLE]);
        }

        return $rules;
    }

    /**
     * The hosts of the public resolvers the address checks may ask
     * (campaigns.addresses.https_resolvers), whichever resolver is in use.
     *
     * @return list<string>
     */
    protected static function resolverHosts(): array
    {
        try {
            $hosts = array_map(
                fn (mixed $address): mixed => is_string($address) ? parse_url($address, PHP_URL_HOST) : null,
                (array) config('campaigns.addresses.https_resolvers'),
            );

            return array_values(array_unique(array_filter($hosts, fn (mixed $host): bool => is_string($host) && $host !== '')));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The built-in drivers' own, read from their classes, with what apps
     * added for theirs.
     *
     * @return array<string, DriverData>
     */
    protected static function drivers(): array
    {
        try {
            $builtIn = DriverManager::sensitiveData();
        } catch (Throwable) {
            $builtIn = [];
        }

        $drivers = [];

        foreach ($builtIn as $name => $data) {
            $drivers[$name] = static::driverData($data);
        }

        foreach (static::$drivers as $name => $data) {
            $own = $drivers[$name] ?? null;

            $drivers[$name] = $own === null ? $data : [
                'webhook' => [
                    'body' => [...$own['webhook']['body'], ...$data['webhook']['body']],
                    'headers' => [...$own['webhook']['headers'], ...$data['webhook']['headers']],
                ],
                'outgoing' => [...$own['outgoing'], ...$data['outgoing']],
            ];
        }

        return $drivers;
    }

    /**
     * A driver's description in its full shape, anything of the wrong type
     * left out.
     *
     * @return DriverData
     */
    protected static function driverData(mixed $data): array
    {
        $data = is_array($data) ? $data : [];
        $webhook = is_array($data['webhook'] ?? null) ? $data['webhook'] : [];
        $outgoing = [];

        foreach (is_array($data['outgoing'] ?? null) ? $data['outgoing'] : [] as $rule) {
            if (! is_array($rule) || ! is_string($rule['host'] ?? null)) {
                continue;
            }

            $outgoing[] = static::rule(
                host: $rule['host'],
                path: is_string($rule['path'] ?? null) ? $rule['path'] : null,
                query: static::strings($rule['query'] ?? []),
                headers: static::strings($rule['headers'] ?? []),
                body: static::strings($rule['body'] ?? []),
                responseHeaders: static::strings($rule['response_headers'] ?? []),
                responseBody: static::strings($rule['response_body'] ?? []),
            );
        }

        return [
            'webhook' => ['body' => static::strings($webhook['body'] ?? []), 'headers' => static::strings($webhook['headers'] ?? [])],
            'outgoing' => $outgoing,
        ];
    }

    /**
     * @param  list<string>  $routes
     * @param  list<string>  $parameters
     * @param  list<string>  $query
     * @param  list<string>  $headers
     * @param  list<string>  $body
     * @param  list<string>  $responseHeaders
     * @param  list<string>  $responseBody
     * @return Rule
     */
    protected static function rule(
        array $routes = [],
        ?string $host = null,
        ?string $path = null,
        array $parameters = [],
        array $query = [],
        array $headers = [],
        array $body = [],
        array $responseHeaders = [],
        array $responseBody = [],
    ): array {
        return [
            'routes' => $routes,
            'host' => $host,
            'path' => $path,
            'parameters' => $parameters,
            'query' => $query,
            'headers' => $headers,
            'body' => $body,
            'response_headers' => $responseHeaders,
            'response_body' => $responseBody,
        ];
    }

    /**
     * A path regex matched from a segment's start: at the text's start or
     * after a slash, so the app's own paths that merely end in the same
     * words don't match.
     */
    protected static function at(string $pattern): string
    {
        return '#(?<![^/])'.$pattern.'#i';
    }

    /**
     * The MCP server's path, or its default when the config can't be read.
     */
    protected static function serverPath(): string
    {
        try {
            return CampaignsServer::path();
        } catch (Throwable) {
            return 'mcp/campaigns';
        }
    }

    /**
     * An address split into what comes before its path (scheme and
     * authority), its host lower-cased without a port or user, its path,
     * its query and its fragment; text without "//" is all path.
     *
     * @return array{0: string, 1: ?string, 2: string, 3: ?string, 4: ?string}
     */
    protected static function parts(string $url): array
    {
        $query = null;
        $fragment = null;

        if (($at = strpos($url, '#')) !== false) {
            $fragment = substr($url, $at + 1);
            $url = substr($url, 0, $at);
        }

        if (($at = strpos($url, '?')) !== false) {
            $query = substr($url, $at + 1);
            $url = substr($url, 0, $at);
        }

        if (preg_match('#^((?:[a-z][a-z0-9+.-]*:)?//([^/]*))(.*)$#is', $url, $match) === 1) {
            $host = strtolower((string) preg_replace(['/^.*@/s', '/:\d*$/'], '', $match[2]));

            return [$match[1], $host, $match[3], $query, $fragment];
        }

        return ['', null, $url, $query, $fragment];
    }

    /**
     * The rules covering an address or a path.
     *
     * @return list<Rule>
     */
    protected static function matching(string $url): array
    {
        [, $host, $path] = static::parts($url);

        return static::rulesFor($host, $path);
    }

    /**
     * @return list<Rule>
     */
    protected static function rulesFor(?string $host, string $path): array
    {
        $rules = [];

        foreach (static::requests() as $rule) {
            if ($rule['path'] !== null && static::matches($rule['path'], $path)) {
                $rules[] = $rule;
            }
        }

        if ($host === null) {
            return $rules;
        }

        foreach (static::outgoing() as $rule) {
            if ($rule['host'] !== null && static::matches($rule['host'], $host) && ($rule['path'] === null || static::matches($rule['path'], $path))) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * Whether a pattern matches the text as written or decoded. A pattern
     * that fails to run counts as matching, so its rule still censors.
     */
    protected static function matches(string $pattern, string $text): bool
    {
        $matched = @preg_match($pattern, $text);

        if ($matched !== 0) {
            return true;
        }

        return str_contains($text, '%') && @preg_match($pattern, rawurldecode($text)) !== 0;
    }

    /**
     * The path with each rule's "secret" group censored, as written or,
     * when only its decoded form shows one, decoded (with ? and # kept
     * encoded, so the path still ends where it did).
     *
     * @param  list<Rule>  $rules
     */
    protected static function censorPath(array $rules, string $path): string
    {
        $patterns = array_values(array_filter(array_map(fn (array $rule): ?string => $rule['path'], $rules), fn (?string $pattern): bool => $pattern !== null && str_contains($pattern, '(?<secret>')));

        if ($patterns === []) {
            return $path;
        }

        $censored = $path;

        foreach ($patterns as $pattern) {
            $censored = static::censorSecret($pattern, $censored);
        }

        if (! str_contains($censored, '%')) {
            return $censored;
        }

        $decoded = rawurldecode($censored);
        $again = $decoded;

        foreach ($patterns as $pattern) {
            $again = static::censorSecret($pattern, $again);
        }

        return $again === $decoded ? $censored : str_replace(['?', '#'], ['%3F', '%23'], $again);
    }

    protected static function censorSecret(string $pattern, string $text): string
    {
        if (@preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return static::CENSORED;
        }

        // From the last match back, so each offset still holds.
        foreach (array_reverse($matches) as $match) {
            [$secret, $at] = $match['secret'] ?? ['', -1];

            if ($at >= 0 && $secret !== '' && $secret !== static::CENSORED) {
                $text = substr_replace($text, static::CENSORED, $at, strlen($secret));
            }
        }

        return $text;
    }

    /**
     * A query string with the named parameters' values censored, compared
     * decoded, in any case and without a trailing [] or [key].
     *
     * @param  list<string>  $names
     */
    protected static function censorQuery(array $names, string $query): string
    {
        $pairs = explode('&', $query);

        foreach ($pairs as $index => $pair) {
            $name = explode('=', $pair, 2)[0];
            $key = strtolower((string) preg_replace('/\[.*$/s', '', urldecode($name)));

            if (in_array($key, $names, true)) {
                $pairs[$index] = $name.'='.static::CENSORED;
            }
        }

        return implode('&', $pairs);
    }

    /**
     * The fields censored from the body's root, or from each entry's root in
     * a list (a JSON-RPC batch, which the MCP server refuses but a client
     * may still send).
     *
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $fields
     * @param  list<string>  $query
     * @return array<array-key, mixed>
     */
    protected static function censorFields(array $body, array $fields, array $query): array
    {
        if (array_is_list($body)) {
            return array_map(fn (mixed $entry): mixed => is_array($entry) ? static::censorFields($entry, $fields, $query) : $entry, $body);
        }

        foreach ($fields as $field) {
            $body = static::censorAt($body, explode('.', $field));
        }

        foreach ($body as $key => $value) {
            if (in_array(strtolower((string) $key), $query, true)) {
                $body[$key] = static::CENSORED;
            }
        }

        return $body;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $path
     * @return array<array-key, mixed>
     */
    protected static function censorAt(array $data, array $path): array
    {
        $segment = strtolower(array_shift($path) ?? '');

        foreach ($data as $key => $value) {
            if (strtolower((string) $key) !== $segment) {
                continue;
            }

            if ($path === []) {
                $data[$key] = static::CENSORED;
            } elseif (is_array($value)) {
                $data[$key] = static::censorAt($value, $path);
            }
        }

        return $data;
    }

    /**
     * The options to censor on a command line, from the package's commands
     * it names.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return list<string>
     */
    protected static function optionsFor(array $arguments): array
    {
        $options = [];

        foreach ($arguments as $argument) {
            // Quoted as Symfony's console writes an input back ('a:b').
            $argument = is_string($argument) ? trim($argument, '\'"') : '';

            if ($argument === '' || str_starts_with($argument, '-')) {
                continue;
            }

            // Symfony's console finds a command by each colon-separated
            // part's prefix ("camp:import-prov").
            $pattern = '{^'.implode('[^:]*:', array_map(fn (string $part): string => preg_quote($part), explode(':', $argument))).'[^:]*$}i';

            foreach (static::COMMANDS as $command => $names) {
                if (strcasecmp($argument, $command) === 0 || (str_contains($argument, ':') && @preg_match($pattern, $command) === 1)) {
                    array_push($options, ...$names);
                }
            }
        }

        return array_values(array_unique($options));
    }

    /**
     * Every value a rule list holds across the rules, lower-cased.
     *
     * @param  list<Rule>  $rules
     * @param  'query'|'headers'|'body'|'response_headers'|'response_body'  $list
     * @return list<string>
     */
    protected static function listed(array $rules, string $list): array
    {
        $values = [];

        foreach ($rules as $rule) {
            foreach ($rule[$list] as $value) {
                $values[] = strtolower($value);
            }
        }

        return array_values(array_unique($values));
    }

    protected static function headerName(string $name): string
    {
        return strtolower(str_replace('_', '-', $name));
    }

    /**
     * A value censored in its shape: a list stays a list.
     */
    protected static function censored(mixed $value): mixed
    {
        return is_array($value) ? array_map(fn (): string => static::CENSORED, $value) : static::CENSORED;
    }

    /**
     * @return list<string>
     */
    protected static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }

    protected static function compiles(string $pattern): bool
    {
        return @preg_match($pattern, '') !== false;
    }
}
