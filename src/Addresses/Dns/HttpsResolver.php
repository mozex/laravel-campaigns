<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Dns;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Public resolvers' JSON API over HTTPS (Cloudflare's, then Google's), many
 * lookups at once and each with a time limit, for an app that would rather
 * have a fast check than keep its lists' domains to its own resolver. Only
 * the domain and its mail servers' names are ever sent, never an address.
 *
 * What the first resolver couldn't tell (a timeout, an HTTP error, a
 * SERVFAIL) the next is asked. Status 3 is a name that doesn't exist, and 0
 * with no record of the type asked is none; any other status couldn't tell.
 */
class HttpsResolver implements Resolver
{
    public const TIMEOUT = 3;

    protected const AT_ONCE = 20;

    /**
     * The seconds below which a lookup isn't worth starting; one given no
     * time at all would have no limit.
     */
    protected const LEAST = 0.05;

    protected const A = 1;

    protected const MX = 15;

    protected const AAAA = 28;

    protected const NO_ERROR = 0;

    protected const NO_SUCH_NAME = 3;

    /**
     * When every lookup must have ended (microtime), or null for the time
     * limit of each alone.
     */
    protected ?float $until = null;

    /**
     * The addresses of the resolvers the config ships, for within(): curl
     * looks a host up through the server's own resolver first, and waits for
     * that past any time limit it was given.
     */
    protected const ADDRESSES = [
        'cloudflare-dns.com' => ['1.1.1.1', '1.0.0.1'],
        'dns.google' => ['8.8.8.8', '8.8.4.4'],
    ];

    /**
     * The same resolver with one time limit over all it is asked, for a
     * person waiting on a form: whatever it hasn't heard by then it couldn't
     * tell. One of the app's own named by a host is never asked then, since
     * finding that host has no limit; one named by its IP address is.
     */
    public function within(float $seconds): static
    {
        $resolver = clone $this;
        $resolver->until = microtime(true) + $seconds;

        return $resolver;
    }

    public function mx(array $domains): array
    {
        $answers = [];

        foreach ($this->ask($domains, static::MX) as $domain => [$records, $missing]) {
            $answers[$domain] = $records === null ? DnsAnswer::unknown() : MxRecords::answer(array_map(function (string $data): array {
                // "10 mail.example.com.", and "0 ." for a domain that takes
                // no mail.
                $parts = explode(' ', trim($data), 2);

                return ['preference' => (int) $parts[0], 'host' => $parts[1] ?? ''];
            }, $records), $missing);
        }

        return $answers;
    }

    public function addresses(array $hosts): array
    {
        $ipv4 = $this->ask($hosts, static::A);
        $ipv6 = $this->ask($hosts, static::AAAA);
        $answers = [];

        foreach ($hosts as $host) {
            $answers[$host] = DnsAnswer::both($this->answer(...$ipv4[$host]), $this->answer(...$ipv6[$host]));
        }

        return $answers;
    }

    public function atOnce(): int
    {
        return static::AT_ONCE;
    }

    /**
     * @param  ?list<string>  $records
     */
    protected function answer(?array $records, bool $missing): DnsAnswer
    {
        return match ($records) {
            null => DnsAnswer::unknown(),
            [] => DnsAnswer::none($missing),
            default => DnsAnswer::records($records),
        };
    }

    /**
     * Each name's records of the type, null where no resolver could tell,
     * and whether the name doesn't exist.
     *
     * @param  list<string>  $names
     * @return array<string, array{0: ?list<string>, 1: bool}>
     */
    protected function ask(array $names, int $type): array
    {
        $answers = array_fill_keys($names, [null, false]);

        foreach ((array) config('campaigns.addresses.https_resolvers') as $resolver) {
            $open = array_keys(array_filter($answers, fn (array $answer): bool => $answer[0] === null));

            $options = is_string($resolver) ? $this->options($resolver) : null;

            if ($open === [] || ! is_string($resolver) || $options === null) {
                continue;
            }

            $open = array_map(strval(...), $open);

            foreach (array_chunk($open, static::AT_ONCE) as $chunk) {
                $seconds = $this->until === null ? static::TIMEOUT : min(static::TIMEOUT, $this->until - microtime(true));

                if ($seconds < static::LEAST) {
                    return $answers;
                }

                $responses = Http::pool(fn (Pool $pool): array => array_map(
                    fn (int $index): mixed => $pool->as((string) $index)
                        ->accept('application/dns-json')
                        ->connectTimeout($seconds)
                        ->timeout($seconds)
                        ->withoutRedirecting()
                        ->withOptions($options)
                        ->get($resolver, ['name' => $chunk[$index], 'type' => $type]),
                    array_keys($chunk),
                ));

                foreach ($chunk as $index => $name) {
                    $answers[$name] = $this->read($responses[$index] ?? null, $type);
                }
            }
        }

        return $answers;
    }

    /**
     * The request options that keep the server's own DNS out of a lookup
     * with a limit over all of it, or null for a resolver that needs it.
     *
     * @return ?array<string, mixed>
     */
    protected function options(string $resolver): ?array
    {
        if ($this->until === null) {
            return [];
        }

        $host = strtolower((string) parse_url($resolver, PHP_URL_HOST));

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $port = parse_url($resolver, PHP_URL_PORT) ?: 443;

        return isset(static::ADDRESSES[$host])
            ? ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', static::ADDRESSES[$host])]]]
            : null;
    }

    /**
     * @return array{0: ?list<string>, 1: bool}
     */
    protected function read(mixed $response, int $type): array
    {
        $body = $response instanceof Response && $response->status() === 200 ? json_decode($response->body(), true) : null;
        $status = is_array($body) ? $body['Status'] ?? null : null;

        if ($status !== static::NO_ERROR && $status !== static::NO_SUCH_NAME || ($body['TC'] ?? false) === true) {
            return [null, false];
        }

        $records = [];

        // An alias's own records (CNAME) come in the same answer.
        foreach (is_array($body['Answer'] ?? null) ? $body['Answer'] : [] as $record) {
            if (is_array($record) && ($record['type'] ?? null) === $type && is_string($record['data'] ?? null)) {
                $records[] = $record['data'];
            }
        }

        return [$records, $status === static::NO_SUCH_NAME];
    }
}
