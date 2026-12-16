<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Addresses\Dns\DnsAnswer;
use Mozex\Campaigns\Addresses\Dns\HttpsResolver;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\Dns\StaticResolver;
use Mozex\Campaigns\Addresses\Dns\SystemResolver;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\CampaignsServiceProvider;

/**
 * PHP's lookup with its answers given by type and name, as
 * dns_get_record() gives them: records, [] or false.
 */
class ScriptedSystemResolver extends SystemResolver
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param  array<int, array<string, list<array<string, mixed>>|false>>  $answers
     */
    public function __construct(protected array $answers) {}

    protected function lookup(string $name, int $type): array|false
    {
        $this->asked[] = "{$type} {$name}";

        return $this->answers[$type][$name];
    }
}

/**
 * @param  list<string>  $data
 * @return array<string, mixed>
 */
function dnsJson(int $status, array $data = [], int $type = 15): array
{
    return [
        'Status' => $status,
        'TC' => false,
        'Question' => [['name' => 'company.io', 'type' => $type]],
        ...($data === [] ? [] : ['Answer' => array_map(fn (string $value): array => ['name' => 'company.io', 'type' => $type, 'TTL' => 300, 'data' => $value], $data)]),
    ];
}

function readsAs(DnsAnswer $answer): string
{
    return match (true) {
        $answer->isUnknown() => 'unknown',
        $answer->isNone() => $answer->missing ? 'missing' : 'none',
        default => implode(' ', $answer->records ?? []).($answer->partial ? ' and maybe more' : ''),
    };
}

it('picks the resolver the config names', function (?string $name, string $class): void {
    app()->offsetUnset(Resolver::class);
    (new CampaignsServiceProvider(app()))->packageRegistered();
    config()->set('campaigns.addresses.resolver', $name);

    expect(app(Resolver::class))->toBeInstanceOf($class);
})->with([['system', SystemResolver::class], [null, SystemResolver::class], ['', SystemResolver::class], ['https', HttpsResolver::class]]);

it('refuses a resolver it doesn\'t know', function (): void {
    (new CampaignsServiceProvider(app()))->packageRegistered();
    config()->set('campaigns.addresses.resolver', 'cloudflare');

    expect(fn () => app(Resolver::class))->toThrow(CampaignsException::class, 'names "cloudflare": it is "system" or "https"');
});

it('reads PHP\'s failed lookup as couldn\'t tell and only an empty one as none', function (): void {
    $resolver = new ScriptedSystemResolver([DNS_MX => [
        'works.io' => [
            ['type' => 'MX', 'pri' => 20, 'target' => 'Backup.Mail.io'],
            ['type' => 'MX', 'pri' => 10, 'target' => 'b.mail.io'],
            ['type' => 'MX', 'pri' => 10, 'target' => 'a.mail.io.'],
        ],
        'nothing.io' => [],
        'failed.io' => false,
        // A domain that says it takes no mail, as PHP gives it on Linux and
        // on Windows.
        'null-linux.io' => [['type' => 'MX', 'pri' => 0, 'target' => '']],
        'null-windows.io' => [['type' => 'MX', 'pri' => 0, 'target' => '.']],
        'mixed.io' => [['type' => 'MX', 'pri' => 0, 'target' => '.'], ['type' => 'MX', 'pri' => 5, 'target' => 'mx.mixed.io']],
        'odd.io' => [['type' => 'MX', 'pri' => 0, 'target' => "m\xFFx.od d.io"]],
    ]]);

    $answers = $resolver->mx(['works.io', 'nothing.io', 'failed.io', 'null-linux.io', 'null-windows.io', 'mixed.io', 'odd.io']);

    expect(array_map(readsAs(...), $answers))->toBe([
        'works.io' => 'a.mail.io b.mail.io backup.mail.io',
        'nothing.io' => 'none',
        'failed.io' => 'unknown',
        'null-linux.io' => '',
        'null-windows.io' => '',
        'mixed.io' => 'mx.mixed.io',
        'odd.io' => 'm?x.od?d.io',
    ])->and($answers['null-linux.io']->records)->toBe([''])
        ->and($resolver->atOnce())->toBe(1);
});

it('asks for IPv6 only where no public IPv4 address came back, and says when half of it couldn\'t be told', function (): void {
    $resolver = new ScriptedSystemResolver([
        DNS_A => [
            'public.io' => [['type' => 'A', 'ip' => '93.184.216.34']],
            'private.io' => [['type' => 'A', 'ip' => '10.0.0.5']],
            'six.io' => [],
            'half.io' => false,
            'private-half.io' => [['type' => 'A', 'ip' => '10.0.0.5']],
            'nowhere.io' => [],
        ],
        DNS_AAAA => [
            'private.io' => [],
            'six.io' => [['type' => 'AAAA', 'ipv6' => '2606:2800:220:1::1']],
            'half.io' => [],
            'private-half.io' => false,
            'nowhere.io' => [],
        ],
    ]);

    expect(array_map(readsAs(...), $resolver->addresses(['public.io', 'private.io', 'six.io', 'half.io', 'private-half.io', 'nowhere.io'])))->toBe([
        'public.io' => '93.184.216.34',
        'private.io' => '10.0.0.5',
        'six.io' => '2606:2800:220:1::1',
        'half.io' => 'unknown',
        'private-half.io' => '10.0.0.5 and maybe more',
        'nowhere.io' => 'none',
    ])->and($resolver->asked)->not->toContain(DNS_AAAA.' public.io');
});

it('asks PHP for the name itself, never one under the server\'s search domains', function (): void {
    $source = (string) file_get_contents((string) (new ReflectionClass(SystemResolver::class))->getFileName());

    expect($source)->toContain("dns_get_record(\$name.'.', \$type)");
});

it('reads the public resolvers\' JSON, asking the next where one couldn\'t tell', function (): void {
    Http::preventStrayRequests();
    $asked = [];
    Http::fake(function (Request $request) use (&$asked) {
        $first = str_starts_with($request->url(), 'https://cloudflare-dns.com/dns-query');
        $name = $request->data()['name'];
        $asked[$first ? 'first' : 'second'][] = $name;

        return match ($name) {
            'works.io' => Http::response(dnsJson(0, ['20 backup.mail.io.', '10 mx.mail.io.'])),
            'null.io' => Http::response(dnsJson(0, ['0 .'])),
            'nothing.io' => Http::response([...dnsJson(0), 'Authority' => [['type' => 6, 'data' => 'ns. admin. 1 2 3 4 5']]]),
            'gone.io' => Http::response(dnsJson(3)),
            // An alias to a name that has no mail servers.
            'alias.io' => Http::response(dnsJson(0, ['elsewhere.io.'], type: 5)),
            'servfail.io' => Http::response(dnsJson(2)),
            'cut.io' => Http::response([...dnsJson(0), 'TC' => true]),
            'second.io' => $first ? Http::failedConnection() : Http::response(dnsJson(0, ['10 mx.second.io.'])),
            'busy.io' => $first ? Http::response('', 429) : Http::response(dnsJson(3)),
            'html.io' => Http::response('<html>'),
        };
    });

    $names = ['works.io', 'null.io', 'nothing.io', 'gone.io', 'alias.io', 'servfail.io', 'cut.io', 'second.io', 'busy.io', 'html.io'];

    expect(array_map(readsAs(...), app(HttpsResolver::class)->mx($names)))->toBe([
        'works.io' => 'mx.mail.io backup.mail.io',
        'null.io' => '',
        'nothing.io' => 'none',
        'gone.io' => 'missing',
        'alias.io' => 'none',
        'servfail.io' => 'unknown',
        'cut.io' => 'unknown',
        'second.io' => 'mx.second.io',
        'busy.io' => 'missing',
        'html.io' => 'unknown',
    ]);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Accept', 'application/dns-json') && (int) $request->data()['type'] === 15);

    expect($asked)->toBe(['first' => $names, 'second' => ['servfail.io', 'cut.io', 'second.io', 'busy.io', 'html.io']]);
});

it('reads both kinds of address over HTTPS, many names at once', function (): void {
    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => Http::response(match ([$request->data()['name'], (int) $request->data()['type']]) {
        ['mx1.io', 1] => dnsJson(0, ['93.184.216.34'], 1),
        ['mx2.io', 28] => dnsJson(0, ['2606:2800:220:1::1'], 28),
        ['mx3.io', 1], ['mx3.io', 28] => dnsJson(3),
        ['mx4.io', 1] => dnsJson(2),
        default => dnsJson(0),
    }));
    $resolver = app(HttpsResolver::class);
    $many = array_map(fn (int $n): string => "host{$n}.io", range(1, 45));

    expect(array_map(readsAs(...), $resolver->addresses(['mx1.io', 'mx2.io', 'mx3.io', 'mx4.io'])))->toBe([
        'mx1.io' => '93.184.216.34',
        'mx2.io' => '2606:2800:220:1::1',
        'mx3.io' => 'missing',
        'mx4.io' => 'unknown',
    ])->and(array_keys($resolver->mx($many)))->toBe($many)
        ->and($resolver->atOnce())->toBeGreaterThan(1);
});

it('can\'t tell when no public resolver is left to ask', function (): void {
    Http::preventStrayRequests();
    Http::fake(fn () => throw new ConnectionException('no route'));
    config()->set('campaigns.addresses.https_resolvers', []);

    expect(readsAs(app(HttpsResolver::class)->mx(['company.io'])['company.io']))->toBe('unknown');
});

it('gives tests fixed answers, a name left out one it can\'t tell about', function (): void {
    $resolver = new StaticResolver(['a.io' => 'mx.a.io', 'b.io' => [], 'c.io' => null], ['mx.a.io' => ['93.184.216.34']]);

    expect(array_map(readsAs(...), $resolver->mx(['a.io', 'b.io', 'c.io', 'd.io'])))->toBe(['a.io' => 'mx.a.io', 'b.io' => 'none', 'c.io' => 'unknown', 'd.io' => 'unknown'])
        ->and(readsAs($resolver->addresses(['mx.a.io'])['mx.a.io']))->toBe('93.184.216.34')
        ->and($resolver->asked)->toBe(['mx a.io', 'mx b.io', 'mx c.io', 'mx d.io', 'addresses mx.a.io']);
});

it('shares one time limit over all it is asked, and then never waits on the server\'s own DNS', function (): void {
    Http::preventStrayRequests();
    $asked = [];
    Http::fake(function (Request $request, array $options) use (&$asked) {
        $asked[] = [parse_url($request->url(), PHP_URL_HOST), $options['curl'][CURLOPT_RESOLVE] ?? null, $options['timeout'] <= 5];

        return Http::response(dnsJson(2));
    });
    config()->set('campaigns.addresses.https_resolvers', [
        'https://cloudflare-dns.com/dns-query', 'https://dns.google/resolve', 'https://dns.example.org/resolve', 'https://9.9.9.9:5053/dns-query', 7,
    ]);

    expect(readsAs(app(HttpsResolver::class)->within(5)->mx(['works.io'])['works.io']))->toBe('unknown')
        ->and($asked)->toBe([
            ['cloudflare-dns.com', ['cloudflare-dns.com:443:1.1.1.1,1.0.0.1'], true],
            ['dns.google', ['dns.google:443:8.8.8.8,8.8.4.4'], true],
            ['9.9.9.9', null, true],
        ]);

    // With no limit over it, each is asked as before, by its own.
    $asked = [];
    app(HttpsResolver::class)->mx(['works.io']);

    expect($asked)->toBe([
        ['cloudflare-dns.com', null, true], ['dns.google', null, true], ['dns.example.org', null, true], ['9.9.9.9', null, true],
    ]);

    // Nothing is asked once the time is gone.
    $asked = [];
    $resolver = app(HttpsResolver::class)->within(0);

    expect(readsAs($resolver->mx(['works.io'])['works.io']))->toBe('unknown')
        ->and(readsAs($resolver->addresses(['mx.works.io'])['mx.works.io']))->toBe('unknown')
        ->and($asked)->toBe([]);
});
