<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Mcp\Server\Testing\TestResponse as McpTestResponse;
use Mozex\Campaigns\Actions\CreateCampaignAction;
use Mozex\Campaigns\Actions\CreateUploadAction;
use Mozex\Campaigns\Actions\ReceiveUploadAction;
use Mozex\Campaigns\Actions\StartCampaignAction;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\Dns\StaticResolver;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Content\EmailContent;
use Mozex\Campaigns\Content\EmailSource;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Enums\UploadPurpose;
use Mozex\Campaigns\Fetching\HostResolver;
use Mozex\Campaigns\Fetching\StaticHostResolver;
use Mozex\Campaigns\Mcp\Tools\CampaignsTool;
use Mozex\Campaigns\Models\ApiToken;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Models\Upload;
use Mozex\Campaigns\OAuth\Connections;
use Mozex\Campaigns\Postmaster\Postmaster;
use Mozex\Campaigns\Postmaster\ServiceAccount;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakeDriver;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Sending\SendFailed;
use Mozex\Campaigns\Support\Stubs;
use Mozex\Campaigns\Support\Token;
use Mozex\Campaigns\Tests\Fixtures\LoadsConfig;
use Mozex\Campaigns\Tests\Fixtures\Mcp\SchemaCheckedServer;
use Mozex\Campaigns\Tests\Fixtures\OAuth\RegistersLogin;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Staff;
use Mozex\Campaigns\Tests\Fixtures\Person;
use Mozex\Campaigns\Tests\Fixtures\Smtp\ScriptedStream;
use Mozex\Campaigns\Tests\Support\TestServer;
use Mozex\Campaigns\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

uses(TestCase::class)->in(__DIR__);

dataset('databases', ['sqlite', 'mysql', 'pgsql']);

// The characters that cost an MCP answer most, read as JSON: a quote takes
// two characters, a control character and the line and paragraph
// separators six (ShownText shows the last two as spaces, so each comes
// with a letter, or a cut text would be all spaces and trimmed away).
dataset('costly characters', ['quotes' => '"', 'control characters' => "\x01x", 'line separators' => "\u{2028}x"]);

/**
 * The actions in a subscriber's consent records, oldest first.
 *
 * @return list<string>
 */
function consentActions(?Subscriber $subscriber): array
{
    return ConsentRecord::query()
        ->where('subscriber_id', $subscriber?->id)
        ->orderBy('id')
        ->get()
        ->map(fn (ConsentRecord $record): string => $record->action->value)
        ->all();
}

/**
 * A sent message and the raw token of its links, as the send job leaves
 * them.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: CampaignMessage, 1: string}
 */
function sentMessage(array $attributes = []): array
{
    $token = Token::generate();

    $message = CampaignMessage::factory()->create([
        'status' => MessageStatus::Sent,
        ...$attributes,
        'token_hash' => Token::hash($token),
    ]);

    return [$message, $token];
}

/**
 * A tiny real image of the given type (2 x 1 pixels), embedded so the tests
 * need no image extension to make one.
 */
function testImage(string $type = 'png'): string
{
    return base64_decode(match ($type) {
        'png' => 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAD0lEQVQImWNgYGBgYGAAAAAHAAHV3tbYAAAAAElFTkSuQmCC',
        'gif' => 'R0lGODdhAgABAIAAAAQCBAAAACwAAAAAAgABAAACAgQKADs=',
        'webp' => 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoCAAEAAUAmJaQAA3AA/v02aAA=',
        'jpeg' => '/9j/4AAQSkZJRgABAQEAYABgAAD//gA+Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBkZWZhdWx0IHF1YWxpdHkK/9sAQwAIBgYHBgUIBwcHCQkICgwUDQwLCwwZEhMPFB0aHx4dGhwcICQuJyAiLCMcHCg3KSwwMTQ0NB8nOT04MjwuMzQy/9sAQwEJCQkMCwwYDQ0YMiEcITIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIy/8AAEQgAAQACAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A+f6KKKAP/9k=',
    });
}

/**
 * A tar archive's bytes (ustar, as GNU tar and bsdtar write one), built by
 * hand so no extension is needed.
 *
 * @param  array<string, string>  $files
 */
function tarOf(array $files): string
{
    $tar = '';

    foreach ($files as $name => $content) {
        $header = str_pad((string) $name, 100, "\0")
            .str_pad('0000644', 8, "\0").str_pad('0000000', 8, "\0").str_pad('0000000', 8, "\0")
            .str_pad(sprintf('%011o', strlen($content)), 12, "\0").str_pad(sprintf('%011o', 0), 12, "\0")
            .'        0'.str_repeat("\0", 100)."ustar\0".'00'.str_repeat("\0", 247);
        $header = substr_replace($header, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($header)))), 148, 8);
        $tar .= $header.str_pad($content, (int) ceil(strlen($content) / 512) * 512, "\0");
    }

    return $tar.str_repeat("\0", 1024);
}

/**
 * A zip's bytes, built in a temporary file that is gone before this
 * returns. $links names entries stored as symbolic links, $encrypted ones
 * stored encrypted.
 *
 * @param  array<string, string>  $files
 * @param  list<string>  $links
 * @param  list<string>  $encrypted
 */
function zipOf(array $files, array $links = [], array $encrypted = []): string
{
    $path = tempnam(sys_get_temp_dir(), 'campaigns-test-zip-');
    $zip = new ZipArchive;

    try {
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $content) {
            // A name of digits alone is an int key.
            $name = (string) $name;
            $zip->addFromString($name, $content);

            if (in_array($name, $links, true)) {
                $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0120777 << 16));
            }

            if (in_array($name, $encrypted, true)) {
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, 'secret');
            }
        }

        $zip->close();

        return (string) file_get_contents($path);
    } finally {
        @unlink($path);
    }
}

/**
 * A tool's structured answer, from laravel/mcp's test response, which
 * offers only assertions on it.
 *
 * @return array<string, mixed>
 */
function structuredContent(McpTestResponse $response): array
{
    /** @var array<string, mixed> */
    return (fn (): ?array => $this->structuredContent())->call($response) ?? [];
}

/**
 * Every tool class in src/Mcp/Tools, found on disk.
 *
 * @return list<class-string<CampaignsTool>>
 */
function toolClasses(): array
{
    $classes = [];

    foreach (glob(dirname(__DIR__).'/src/Mcp/Tools/*Tool.php') ?: [] as $file) {
        $class = 'Mozex\\Campaigns\\Mcp\\Tools\\'.basename($file, '.php');

        if (! (new ReflectionClass($class))->isAbstract()) {
            /** @var class-string<CampaignsTool> $class */
            $classes[] = $class;
        }
    }

    return $classes;
}

/**
 * The campaigns server under test, checking every tool's answer against
 * that tool's output schema as a client does. Sign in with actingAs().
 */
function mcpServer(): SchemaCheckedServer
{
    return new SchemaCheckedServer;
}

/**
 * The campaigns server as an agent signed in with these rights: a package
 * token ("laptop" with full rights, "reader" with read), or a person named
 * "Ann Agent" signed in through a stand-in for an app's own guard, whose
 * model answers these rights. Every answer is checked against its tool's
 * output schema.
 */
function agent(Rights $rights = Rights::Full, bool $person = false): PendingTestResponse
{
    if (! $person) {
        $name = $rights === Rights::Full ? 'laptop' : 'reader';
        $token = ApiToken::query()->where('name', $name)->first() ?? ApiToken::factory()->create(['name' => $name, 'rights' => $rights]);

        return mcpServer()->actingAs($token, 'campaigns');
    }

    config(['auth.guards.people' => ['driver' => 'people']]);
    Auth::viaRequest('people', fn (): ?Person => null);

    return mcpServer()->actingAs(new Person(['id' => 7, 'name' => 'Ann Agent', 'rights' => $rights->value]), 'people');
}

/**
 * A CSV of contacts sent through an upload link, ready for an import to
 * read. Fake the uploads disk first (Storage::fake('local')).
 */
function contactsUpload(string $csv): Upload
{
    return app(ReceiveUploadAction::class)->execute(app(CreateUploadAction::class)->execute(UploadPurpose::Contacts)->uuid, $csv);
}

/**
 * An email (one HTML file or a zip) sent through an upload link, ready for
 * a tool to read. Fake the uploads disk first (Storage::fake('local')).
 */
function emailUpload(string $bytes): Upload
{
    return app(ReceiveUploadAction::class)->execute(app(CreateUploadAction::class)->execute(UploadPurpose::Email)->uuid, $bytes);
}

/**
 * Campaigns come from news.example.com, and sending is on.
 */
function sendFromExample(): void
{
    config()->set('campaigns.mail.from', ['address' => 'news@news.example.com', 'name' => 'Example News']);
    config()->set('campaigns.enabled', true);
}

/**
 * A subscriber with a subscription in the given status on each list.
 *
 * @param  list<CampaignList>  $lists
 * @param  array<string, mixed>  $attributes
 */
function subscriberOn(array $lists, array $attributes = [], SubscriptionStatus $status = SubscriptionStatus::Subscribed): Subscriber
{
    $subscriber = Subscriber::factory()->create($attributes);

    foreach ($lists as $list) {
        Subscription::factory()->for($list, 'list')->for($subscriber)->create(['status' => $status]);
    }

    return $subscriber;
}

/**
 * A campaign started on a list of new subscribers, with the given pace: its
 * recipients frozen into pending messages in send order, and sending (or
 * scheduled, given a time). Sending is on and goes to the fake driver.
 *
 * @param  int|list<string>  $recipients  how many, or their addresses
 * @param  array<string, mixed>  $pace
 */
function sendingCampaign(int|array $recipients, array $pace = [], string $key = 'news', string $list = 'readers', ?CarbonInterface $at = null): Campaign
{
    sendFromExample();
    config()->set('campaigns.driver', 'fake');

    $target = CampaignList::query()->where('key', $list)->first() ?? CampaignList::factory()->create(['key' => $list]);
    $emails = is_int($recipients) ? array_map(fn (int $i): string => "{$key}-{$i}@example.org", range(1, $recipients)) : $recipients;

    foreach ($emails as $email) {
        subscriberOn([$target], ['email' => $email]);
    }

    $campaign = app(CreateCampaignAction::class)->execute($key, 'News', EmailSource::contents([campaignEmail()]), ['lists' => [$list]])->campaign;

    return app(StartCampaignAction::class)->execute($campaign, CampaignAudience::for($campaign)->recipients()->count(), $at, $pace);
}

/**
 * $count of a campaign's emails the provider took, written in one go (the
 * stop-loss and the report read thousands): delivered, sent at the given
 * time (an hour ago), to addresses of no subscriber, with the given columns
 * replaced (a hard bounce, a spam report, an unsubscribe).
 *
 * @param  array<string, mixed>  $columns
 */
function sends(Campaign $campaign, int $count, array $columns = [], ?CarbonInterface $at = null): void
{
    $at ??= now()->subHour();
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $rows[] = [
            'uuid' => (string) Str::uuid(),
            'campaign_id' => $campaign->id,
            'email' => 'r'.Str::lower(Str::random(16)).'@example.org',
            'position' => random_int(0, 1_000_000),
            'status' => MessageStatus::Delivered->value,
            'driver' => 'fake',
            'sent_at' => $at,
            'delivered_at' => $at,
            'created_at' => now(),
            'updated_at' => now(),
            ...$columns,
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        CampaignMessage::query()->insert($chunk);
    }
}

/**
 * The columns of a hard bounce, for sends().
 *
 * @return array<string, mixed>
 */
function hardBounce(): array
{
    return ['status' => MessageStatus::Failed->value, 'failed_at' => now(), 'failure_reason' => 'hard_bounce'];
}

/**
 * The fake driver the manager built (the active one, which TestCase sets),
 * or the one a test swapped in under its name.
 */
function fakeDriver(): FakeDriver
{
    /** @var FakeDriver */
    return app(DriverManager::class)->get('fake');
}

/**
 * One of Mailgun's documented webhook payloads (its event-data), from
 * tests/Fixtures/Mailgun, with the given fields replaced (nested arrays
 * merge, so ['user-variables' => [...]] turns its [] into an object).
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function mailgunEvent(string $name, array $changes = []): array
{
    /** @var array<string, mixed> $event */
    $event = json_decode((string) file_get_contents(__DIR__."/Fixtures/Mailgun/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);

    return array_replace_recursive($event, $changes);
}

/**
 * One of Amazon SES's documented event records, from tests/Fixtures/Ses, in
 * the envelope EventBridge posts it in (its detail), dated now, with the
 * given fields replaced (nested arrays merge).
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function sesEvent(string $name, array $changes = []): array
{
    /** @var array<string, mixed> $event */
    $event = json_decode((string) file_get_contents(__DIR__."/Fixtures/Ses/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);

    return array_replace_recursive($event, ['time' => now()->utc()->format('Y-m-d\TH:i:s\Z')], $changes);
}

/**
 * One of Mailgun's documented webhook payloads as its Logs API gives the same
 * event (POST /v1/analytics/logs): an ISO "@timestamp" for the Unix
 * "timestamp", user-variables as a JSON string, delivered-at as a time.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function mailgunLogItem(string $name, array $changes = []): array
{
    $event = mailgunEvent($name, $changes);
    $variables = $event['user-variables'] ?? [];

    $event['@timestamp'] = Carbon::createFromTimestampUTC((float) $event['timestamp'])->format('Y-m-d\TH:i:s.v\Z');
    $event['user-variables'] = (string) json_encode($variables === [] ? new stdClass : $variables);
    unset($event['timestamp']);

    if (is_numeric($event['delivered-at'] ?? null)) {
        $event['delivered-at'] = Carbon::createFromTimestampUTC((float) $event['delivered-at'])->format('Y-m-d\TH:i:s.v\Z');
    }

    return $event;
}

/**
 * A Logs API answer in the documented shape (tests/Fixtures/Mailgun/logs.json)
 * holding the given items, and the next page's token (none: the last page).
 *
 * @param  list<array<string, mixed>>  $items
 * @return array<string, mixed>
 */
function mailgunLogs(array $items, ?string $next = null): array
{
    /** @var array<string, mixed> $answer */
    $answer = json_decode((string) file_get_contents(__DIR__.'/Fixtures/Mailgun/logs.json'), true, flags: JSON_THROW_ON_ERROR);

    $answer['items'] = $items;
    $answer['pagination'] = array_filter(['next' => $next, 'total' => count($items)]);

    return $answer;
}

/**
 * One day's item in a Metrics API answer, in the documented shape
 * (tests/Fixtures/Mailgun/metrics.json): its time dimension the day's first
 * instant (UTC) as an RFC 2822 time.
 *
 * @param  array<string, mixed>  $metrics
 * @return array<string, mixed>
 */
function mailgunMetricsDay(CarbonInterface $day, array $metrics): array
{
    $time = Carbon::instance($day)->utc()->startOfDay()->toRfc2822String();

    return ['metrics' => $metrics, 'dimensions' => [['dimension' => 'time', 'value' => $time, 'display_value' => $time]]];
}

/**
 * A webhook request's body as Mailgun posts it: the event, and a signature
 * of its timestamp (now, unless given) and token made with the given key.
 *
 * @param  array<string, mixed>  $event
 * @return array{signature: array{timestamp: string, token: string, signature: string}, event-data: array<string, mixed>}
 */
function mailgunWebhook(array $event, ?string $token = null, ?int $timestamp = null, string $key = 'webhook-signing-key'): array
{
    $timestamp = (string) ($timestamp ?? now()->getTimestamp());
    $token ??= Str::random(50);

    return [
        'signature' => [
            'timestamp' => $timestamp,
            'token' => $token,
            'signature' => hash_hmac('sha256', $timestamp.$token, $key),
        ],
        'event-data' => $event,
    ];
}

/**
 * One locale's email that meets the revision rules.
 */
function campaignEmail(string $locale = 'en', string $html = '<p>Hello</p>{{footer}}', ?string $text = null): EmailContent
{
    return new EmailContent(locale: $locale, subject: 'News', html: $html, text: $text);
}

/**
 * A throwaway RSA key pair for a Google service account, made once a run
 * (a key file in the repository would read as a leaked secret), with the
 * fixture's OpenSSL configuration, since some systems have none for making
 * keys.
 *
 * @return array{private: string, public: string}
 */
function googleKey(): array
{
    static $key = null;

    if ($key === null) {
        $options = ['config' => __DIR__.'/Fixtures/Google/openssl.cnf', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $pair = openssl_pkey_new($options);

        if ($pair === false || ! openssl_pkey_export($pair, $private, null, $options)) {
            throw new RuntimeException('OpenSSL couldn\'t make a test key.');
        }

        $key = ['private' => (string) $private, 'public' => (string) openssl_pkey_get_details($pair)['key']];
    }

    return $key;
}

/**
 * A service account's JSON key file as campaigns.postmaster.credentials
 * holds it, base64-encoded, with the given fields replaced. Its token_uri
 * points away from Google, which the sign-in must ignore.
 *
 * @param  array<string, mixed>  $changes
 */
function googleCredentials(array $changes = []): string
{
    return base64_encode((string) json_encode([
        'type' => 'service_account',
        'project_id' => 'example-project',
        'private_key_id' => 'test-key',
        'private_key' => googleKey()['private'],
        'client_email' => 'reader@example-project.iam.gserviceaccount.com',
        'token_uri' => 'https://token.example.com/token',
        ...$changes,
    ], JSON_THROW_ON_ERROR));
}

/**
 * Postmaster Tools' domainStats:query answer for the given values, by UTC
 * date and the name each metric was asked by (GmailReading::METRICS): a
 * float goes as floatValue, a string as intValue, as Google sends them.
 *
 * @param  array<string, array<string, float|string>>  $days
 * @return array<string, mixed>
 */
function postmasterStats(array $days, ?string $next = null): array
{
    $stats = [];

    foreach ($days as $date => $values) {
        [$year, $month, $day] = array_map(intval(...), explode('-', $date));

        foreach ($values as $name => $value) {
            $stats[] = [
                'name' => "domains/news.example.com/domainStats/{$date}/{$name}",
                'metric' => $name,
                'date' => ['year' => $year, 'month' => $month, 'day' => $day],
                'value' => is_string($value) ? ['intValue' => $value] : ['floatValue' => $value],
            ];
        }
    }

    return array_filter(['domainStats' => $stats, 'nextPageToken' => $next]);
}

/**
 * Fakes Google's sign-in and Postmaster Tools for the Gmail reading, under
 * Http::preventStrayRequests(), with the key in the config. Each answer is
 * an array (its JSON), a response, or a closure.
 *
 * @param  array<string, mixed>|PromiseInterface|Closure  $stats
 * @param  array<string, mixed>|PromiseInterface|Closure|null  $compliance  the fixture's when null
 * @param  array<string, mixed>|PromiseInterface|Closure|null  $token  a token's when null
 */
function fakeGoogle(array|PromiseInterface|Closure $stats = [], array|PromiseInterface|Closure|null $compliance = null, array|PromiseInterface|Closure|null $token = null): void
{
    config(['campaigns.postmaster.credentials' => googleCredentials()]);

    $answer = fn (array|PromiseInterface|Closure $answer): PromiseInterface|Closure => is_array($answer) ? Http::response($answer) : $answer;

    Http::preventStrayRequests();
    Http::fake([
        ServiceAccount::TOKEN_URL => $answer($token ?? ['access_token' => 'test-access-token', 'expires_in' => 3599, 'token_type' => 'Bearer']),
        Postmaster::API.'domains/*/domainStats:query' => $answer($stats),
        Postmaster::API.'domains/*/complianceStatus' => $answer($compliance ?? json_decode((string) file_get_contents(__DIR__.'/Fixtures/Google/compliance.json'), true, flags: JSON_THROW_ON_ERROR)),
    ]);
}

/**
 * Pins what host names resolve to, so code that fetches through the
 * package's guard never makes a real DNS lookup.
 *
 * @param  array<string, string|list<string>>  $hosts
 */
function resolveHosts(array $hosts): void
{
    app()->instance(HostResolver::class, new StaticHostResolver($hosts));
}

/**
 * Answers the address checks' lookups with these mail servers and
 * addresses, and Gmail's beside them, since the checks trust no resolver
 * that can't find those. A name left out is one the lookup couldn't tell
 * about.
 *
 * @param  array<string, string|list<string>|null>  $mx
 * @param  array<string, string|list<string>|null>  $addresses
 */
function resolveDomains(array $mx = [], array $addresses = []): StaticResolver
{
    $resolver = new StaticResolver(
        [...['gmail.com' => 'gmail-smtp-in.l.google.com'], ...$mx],
        [...['gmail-smtp-in.l.google.com' => '142.250.102.27'], ...$addresses],
    );
    app()->instance(Resolver::class, $resolver);

    return $resolver;
}

/**
 * Moves the running test from the in-memory SQLite database to a real MySQL
 * or PostgreSQL server, in this process's own database there with the
 * package's tables empty (TestServer), or skips the test when no server
 * listens. The defaults match the CI service containers; the
 * CAMPAIGNS_TEST_* variables point at a server with other credentials.
 */
function useDatabase(string $driver): void
{
    if ($driver === 'sqlite') {
        return;
    }

    // CI starts both servers, so a missing one there is a broken run, not a
    // reason to skip. A server that listens and refuses (its connections all
    // taken, a wrong password) is an error anywhere.
    if (! env('GITHUB_ACTIONS') && ! TestServer::listens($driver)) {
        test()->markTestSkipped("No {$driver} server listens.");
    }

    TestServer::use($driver);
}

/**
 * One rendered email, as the drivers' tests send it.
 */
function outgoing(bool $isTest = false, bool $trackOpens = true, bool $trackClicks = true, string $to = 'reader@example.org'): OutgoingMessage
{
    return new OutgoingMessage(
        uuid: '0a1b2c3d-0000-4000-8000-000000000001',
        to: $to,
        fromEmail: 'news@news.example.com',
        fromName: 'Example News',
        replyTo: 'help@example.com',
        subject: 'Spring sale',
        html: '<p>Hello</p>',
        text: 'Hello',
        unsubscribeUrl: 'https://app.example.com/campaigns/u/abc',
        tag: 'spring-sale',
        trackOpens: $trackOpens,
        trackClicks: $trackClicks,
        isTest: $isTest,
        listId: 'campaigns.news.example.com',
    );
}

/**
 * The refusal a send throws.
 */
function sendFailure(Closure $send): SendFailed
{
    try {
        $send();
    } catch (SendFailed $failed) {
        return $failed;
    }

    throw new RuntimeException('Nothing was refused.');
}

/**
 * Makes the campaigns mailer the smtp transport over a scripted server
 * (tests/Fixtures/Smtp/ScriptedStream), and returns that transport.
 */
function scriptedSmtp(ScriptedStream $stream): EsmtpTransport
{
    $transport = new EsmtpTransport('relay.example.com', 25, false, null, null, $stream);

    Mail::extend('scripted', fn (): EsmtpTransport => $transport);
    config()->set('mail.mailers.campaigns', ['transport' => 'scripted']);
    Mail::purge('campaigns');

    return $transport;
}

/**
 * Boots the app again with this config already loaded when the package
 * registers, as an app's config files hold it, so what the package reads
 * while registering (the campaigns mailer, the test runner's defaults) sees
 * it. Providers in $before register ahead of the package's too.
 *
 * @param  array<string, mixed>  $config
 * @param  list<class-string<ServiceProvider>>  $before
 */
function bootWithConfig(array $config, array $before = []): void
{
    LoadsConfig::$config = $config;

    test()->rebootWith([], [LoadsConfig::class, ...$before]);
}

/**
 * Boots the app again with the package's sign-in for chat apps on: an https
 * links' base, a session guard whose Eloquent model grants campaign rights,
 * and a login page a provider registers after the package's routes, unless
 * the test gives its own config or providers.
 *
 * @param  array<string, mixed>  $config
 * @param  list<class-string<ServiceProvider>>  $before
 * @param  ?list<class-string<ServiceProvider>>  $after
 */
function bootSignIn(array $config = [], array $before = [], ?array $after = null): void
{
    test()->rebootWith([
        'campaigns.url' => 'https://app.example.com',
        'auth.providers.users.model' => Staff::class,
        ...$config,
    ], $before, $after ?? [RegistersLogin::class]);
}

/**
 * Every route compiled and loaded back, as `php artisan route:cache` leaves
 * them.
 */
function cacheRoutes(): void
{
    $router = app('router');

    foreach ($router->getRoutes() as $route) {
        $route->prepareForSerialization();
    }

    $router->setCompiledRoutes($router->getRoutes()->compile());
}

const CLAUDE_DOCUMENT = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

const CLAUDE_CODE_DOCUMENT = 'https://claude.ai/oauth/claude-code-client-metadata';

/**
 * A client metadata document as Anthropic and OpenAI publish theirs.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function clientDocument(string $url = CLAUDE_DOCUMENT, array $overrides = []): array
{
    return [
        'client_id' => $url,
        'client_name' => 'Claude',
        'client_uri' => 'https://claude.ai',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
        ...$overrides,
    ];
}

/**
 * A PKCE verifier and its S256 challenge.
 *
 * @return array{0: string, 1: string}
 */
function pkce(): array
{
    $verifier = Str::random(64);

    return [$verifier, Connections::challenge($verifier)];
}

/**
 * The consent page's address as a chat app opens it, for the sign-in that
 * bootSignIn() sets up.
 *
 * @param  array<string, string>  $overrides
 */
function authorizeUrl(string $clientId, string $redirect, string $challenge, array $overrides = []): string
{
    return '/mcp/campaigns/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => $redirect,
        'state' => 'state-123',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'scope' => 'campaigns',
        'resource' => 'https://app.example.com/mcp/campaigns',
        ...$overrides,
    ], '', '&', PHP_QUERY_RFC3986);
}

/**
 * The sealed approval the form on a shown consent page posts.
 *
 * @param  TestResponse<Response>  $page
 */
function consentApproval(TestResponse $page): string
{
    return preg_match('/name="approval" value="([^"]+)"/', (string) $page->getContent(), $match) === 1
        ? $match[1]
        : throw new RuntimeException('The page has no approve form.');
}

/**
 * The query a redirect back to a chat app carries.
 *
 * @param  TestResponse<Response>  $response
 * @return array<array-key, mixed>
 */
function redirectAnswer(TestResponse $response): array
{
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return $query;
}

/**
 * A person signed in to the app approving a chat app's sign-in: the
 * redirect's query, with its code.
 *
 * @return array<array-key, mixed>
 */
function approveSignIn(Authenticatable $person, string $url): array
{
    test()->actingAs($person, 'web');

    $page = test()->get($url)->assertOk();
    $response = test()->post('/mcp/campaigns/oauth/authorize', ['approval' => consentApproval($page), 'decision' => 'approve'])->assertRedirect();

    return redirectAnswer($response);
}

/**
 * A call to the token endpoint, as a chat app posts its form.
 *
 * @param  array<string, string>  $form
 * @return TestResponse<Response>
 */
function tokenRequest(array $form): TestResponse
{
    return test()->post('/mcp/campaigns/oauth/token', $form);
}

/**
 * The whole sign-in for a person and a client: the first token answer.
 *
 * @return array<string, mixed>
 */
function connectThroughSignIn(Authenticatable $person, string $clientId, string $redirect): array
{
    [$verifier, $challenge] = pkce();
    $answer = approveSignIn($person, authorizeUrl($clientId, $redirect, $challenge));

    app('auth')->forgetGuards();

    return tokenRequest([
        'grant_type' => 'authorization_code',
        'code' => (string) $answer['code'],
        'code_verifier' => $verifier,
        'client_id' => $clientId,
        'redirect_uri' => $redirect,
    ])->assertOk()->json();
}

/**
 * A tool call to the campaigns server with a bearer token, over HTTP.
 *
 * @return TestResponse<Response>
 */
function bearerCall(string $token, string $tool = 'get_overview'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/mcp/campaigns', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) []]], [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => "Bearer {$token}",
    ]);
}

/**
 * update_settings' changes, nested as its schema takes them (pace, then
 * first_day), from changes keyed by each setting's dotted name.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function settingChanges(array $changes): array
{
    $nested = [];

    foreach ($changes as $key => $change) {
        if (str_contains($key, '.')) {
            [$group, $name] = explode('.', $key, 2);
            $nested[$group][$name] = $change;
        } else {
            $nested[$key] = $change;
        }
    }

    return $nested;
}

/**
 * Takes everything the 1.2 migration adds back out of the test's tables, as
 * an app that updated the package and hasn't migrated has them.
 */
function withoutOrderStub(): void
{
    Schema::table('campaign_messages', fn (Blueprint $table) => $table->dropIndex(['campaign_id', 'risk_group', 'sent_at']));
    Schema::table('campaign_messages', fn (Blueprint $table) => $table->dropColumn(['tier']));
    Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn(['risk_groups', 'send_order', 'waiting_count', 'order_settings']));
    Schema::table('campaign_subscribers', fn (Blueprint $table) => $table->dropColumn(['validation', 'validation_reasons', 'validation_checksum', 'validated_at']));
    Schema::drop('campaign_validation_runs');
    app(Stubs::class)->forget();
}

/**
 * Takes everything the 1.1 migration adds back out of the test's tables, and
 * the 1.2 one's, which an app runs after it.
 */
function withoutAddressStub(): void
{
    withoutOrderStub();
    Schema::drop('campaign_domains');
    Schema::drop('campaign_address_runs');
    Schema::drop('campaign_delivery_reads');
    Schema::drop('campaign_block_batches');
    Schema::table('campaign_messages', fn (Blueprint $table) => $table->dropColumn(['failure_status', 'failure_no_mail', 'risk_group', 'bounce_risk']));
    Schema::table('campaign_subscribers', function (Blueprint $table): void {
        $table->dropIndex(['blocked_batch_id']);
        $table->dropIndex(['domain']);
        $table->dropIndex(['inbox']);
    });
    Schema::table('campaign_subscribers', fn (Blueprint $table) => $table->dropColumn([
        'blocked_batch_id', 'domain', 'inbox', 'address_state', 'address_reasons', 'address_rules', 'address_checksum',
        'proven_at', 'proven_by', 'failed_at', 'failure_status', 'real_person_at', 'address_checked_at',
    ]));
    app(Stubs::class)->forget();
}
