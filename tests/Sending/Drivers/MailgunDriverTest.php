<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\CampaignsServiceProvider;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\SendFailure;
use Mozex\Campaigns\Enums\SuppressionType;
use Mozex\Campaigns\Sending\Delivery;
use Mozex\Campaigns\Sending\Drivers\MailgunDriver;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Sending\Suppression;
use Mozex\Campaigns\Sending\Usage;
use Mozex\Campaigns\Support\Docs;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunApiTransport;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * A campaigns mailer on Mailgun's API whose HTTP requests go to $respond,
 * which gets what Symfony's real transport would post.
 *
 * @param  Closure(string, string, array<string, mixed>): MockResponse  $respond
 */
function mailgunMailer(Closure $respond): void
{
    config()->set('mail.mailers.campaigns', [
        'transport' => 'mailgun',
        'scheme' => 'api',
        'secret' => 'key-test',
        'domain' => 'news.example.com',
        'endpoint' => 'api.eu.mailgun.net',
    ]);

    Mail::mailer('campaigns')->setSymfonyTransport(
        new MailgunApiTransport('key-test', 'news.example.com', 'eu', new MockHttpClient($respond)),
    );
}

/**
 * The multipart form fields a request posted, each name with its values.
 *
 * @param  array<string, mixed>  $options
 * @return array<string, list<string>>
 */
function postedFields(array $options): array
{
    $body = $options['body'];

    if ($body instanceof Closure) {
        $read = '';

        while (($chunk = $body(8192)) !== '') {
            $read .= $chunk;
        }

        $body = $read;
    }

    /** @var list<string> $headers */
    $headers = $options['headers'];
    preg_match('/boundary=([^\s;]+)/', implode("\n", $headers), $boundary);

    $fields = [];

    foreach (explode('--'.$boundary[1], (string) $body) as $part) {
        if (preg_match('/name="([^"]+)"/', $part, $name) !== 1) {
            continue;
        }

        $fields[$name[1]][] = substr(explode("\r\n\r\n", $part, 2)[1], 0, -2);
    }

    return $fields;
}

it('posts the message as Mailgun\'s API fields, with Mailgun\'s tracking off however the package tracks it, and keeps the bare id', function (): void {
    $requests = [];

    mailgunMailer(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = [$method, $url, postedFields($options), $options];

        return new MockResponse('{"id":"<20261029.abc@news.example.com>","message":"Queued. Thank you."}', ['http_code' => 200]);
    });

    $receipt = app(MailgunDriver::class)->send(outgoing(trackOpens: false));
    $test = app(MailgunDriver::class)->send(outgoing(isTest: true));

    [$method, $url, $fields, $options] = $requests[0];

    expect($receipt->providerMessageId)->toBe('20261029.abc@news.example.com')
        ->and($test->providerMessageId)->toBe('20261029.abc@news.example.com')
        ->and($method)->toBe('POST')
        ->and($url)->toBe('https://api.eu.mailgun.net/v3/news.example.com/messages')
        ->and(implode("\n", $options['headers']))->toContain('Authorization: Basic '.base64_encode('api:key-test'))
        ->and($fields['from'])->toBe(['"Example News" <news@news.example.com>'])
        ->and($fields['to'])->toBe(['reader@example.org'])
        ->and($fields['subject'])->toBe(['Spring sale'])
        ->and($fields['html'])->toBe(['<p>Hello</p>'])
        ->and($fields['text'])->toBe(['Hello'])
        ->and($fields['h:Reply-To'])->toBe(['help@example.com'])
        ->and($fields['h:List-Unsubscribe'])->toBe(['<https://app.example.com/campaigns/u/abc>'])
        ->and($fields['h:List-Unsubscribe-Post'])->toBe(['List-Unsubscribe=One-Click'])
        ->and($fields['h:List-Id'])->toBe(['<campaigns.news.example.com>'])
        ->and($fields['o:tag'])->toBe(['spring-sale'])
        ->and($fields['v:campaign-message'])->toBe(['0a1b2c3d-0000-4000-8000-000000000001'])
        ->and($fields)->not->toHaveKey('v:campaign-test')
        ->and($fields['o:tracking-opens'])->toBe(['no'])
        ->and($fields['o:tracking-clicks'])->toBe(['no'])
        ->and(array_filter(array_keys($fields), fn (string $name): bool => str_starts_with($name, 'h:o:') || str_starts_with($name, 'h:X-Mailgun')))->toBe([])
        ->and($requests[1][2]['v:campaign-test'])->toBe(['0a1b2c3d-0000-4000-8000-000000000001'])
        ->and($requests[1][2])->not->toHaveKey('v:campaign-message')
        ->and($requests[1][2]['o:tracking-opens'])->toBe(['no'])
        ->and($requests[1][2]['o:tracking-clicks'])->toBe(['no']);
});

it('tells what Mailgun\'s answer means for the message, without its addresses', function (int $status, string $body, SendFailure $failure): void {
    mailgunMailer(fn (): MockResponse => new MockResponse($body, ['http_code' => $status]));

    $failed = sendFailure(fn () => app(MailgunDriver::class)->send(outgoing()));

    expect($failed->failure)->toBe($failure)
        ->and($failed->status)->toBe($status)
        ->and($failed->getMessage())->toStartWith("Mailgun answered {$status}")
        ->and($failed->getMessage())->not->toContain('reader@example.org')
        ->and($failed->getPrevious())->toBeNull();
})->with([
    'rate limited' => [429, '{"message":"Domain news.example.com is not allowed to send: account-requests-per-sec limit exceeded, try again after 120 seconds"}', SendFailure::NotAccepted],
    'a server error' => [500, '{"message":"Internal Server Error"}', SendFailure::NotAccepted],
    'a bad gateway' => [502, '<html><body>Bad Gateway</body></html>', SendFailure::NotAccepted],
    'unavailable' => [503, '{"message":"Service Unavailable"}', SendFailure::NotAccepted],
    'a wrong key' => [401, 'Forbidden', SendFailure::DomainRefused],
    'a refused domain' => [403, '{"message":"Domain news.example.com is not allowed to send: domain is disabled"}', SendFailure::DomainRefused],
    'an unknown domain' => [404, '{"message":"Domain not found"}', SendFailure::DomainRefused],
    'a refused message' => [400, '{"message":"\'to\' parameter is not a valid address: reader@example.org"}', SendFailure::Unclear],
    'too large' => [413, '{"message":"Request entity too large"}', SendFailure::Unclear],
    'a gateway timeout, which may have gone through' => [504, '<html><body>Gateway Timeout</body></html>', SendFailure::Unclear],
    'an answer that isn\'t JSON' => [200, 'not json for reader@example.org', SendFailure::Unclear],
]);

it('treats a connection lost before Mailgun answered as unclear, never as not taken', function (): void {
    mailgunMailer(fn (): MockResponse => new MockResponse('', ['error' => 'Idle timeout reached for "https://api.eu.mailgun.net".']));

    $failed = sendFailure(fn () => app(MailgunDriver::class)->send(outgoing()));

    expect($failed->failure)->toBe(SendFailure::Unclear)
        ->and($failed->status)->toBeNull()
        ->and($failed->getPrevious())->toBeNull();
});

// Every transport here points nowhere real (a closed local port, or one that
// delivers nothing), so a guard that stopped refusing could never reach a
// real server.
it('refuses for the domain, before anything goes out, a mailer that would put Mailgun\'s options in the email', function (Closure $setUp, string $says): void {
    $setUp();

    $failed = sendFailure(fn () => app(MailgunDriver::class)->send(outgoing()));

    expect($failed->failure)->toBe(SendFailure::DomainRefused)
        ->and($failed->getMessage())->toContain($says);
})->with([
    'Mailgun\'s MIME scheme' => [fn () => config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'secret' => 'key-test', 'domain' => 'news.example.com', 'endpoint' => '127.0.0.1:9']), "'scheme' => 'api'"],
    'an SMTP transport' => [function (): void {
        config()->set('mail.mailers.campaigns', ['transport' => 'array']);
        Mail::mailer('campaigns')->setSymfonyTransport(new EsmtpTransport('127.0.0.1', 9));
    }, "'scheme' => 'api'"],
    'another transport' => [function (): void {
        config()->set('mail.mailers.campaigns', ['transport' => 'array']);
        Mail::mailer('campaigns')->setSymfonyTransport(new NullTransport);
    }, "'scheme' => 'api'"],
    'none defined' => [fn () => config()->set('mail.mailers.campaigns', []), "can't be used"],
    // Laravel would swap a null secret's whole config for services.mailgun,
    // the transactional domain and key, which here would deliver.
    'an unset secret' => [function (): void {
        config()->set('services.mailgun', ['secret' => 'key-transactional', 'domain' => 'example.com', 'scheme' => 'api', 'endpoint' => '127.0.0.1:9']);
        config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => null, 'domain' => 'news.example.com']);
    }, 'The campaigns mailer "campaigns" has an empty secret: set CAMPAIGNS_MAILGUN_SECRET (campaigns.drivers.mailgun.secret), or in a mailer of your own set its secret or remove the key to send with services.mailgun\'s settings.'],
    // Laravel passes the domain as the DSN's password, which Symfony refuses
    // in its own words.
    'no domain' => [fn () => config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-test', 'domain' => null]), 'has no domain: set CAMPAIGNS_MAILGUN_DOMAIN'],
    'a blank secret' => [fn () => config()->set('mail.mailers.campaigns', ['transport' => 'Mailgun ', 'scheme' => 'api', 'secret' => '  ', 'domain' => 'news.example.com', 'endpoint' => '127.0.0.1:9']), 'has an empty secret'],
    'none named' => [fn () => config()->set('campaigns.mail.mailer', ''), 'No campaigns mailer is named'],
    'the log mailer in production' => [function (): void {
        config()->set('mail.mailers.campaigns', ['transport' => 'log']);
        app()->detectEnvironment(fn (): string => 'production');
    }, 'delivers nothing'],
]);

it('sends through the log and array mailers locally, as the campaign says whatever the app\'s mail config adds', function (): void {
    config()->set('mail.reply_to', ['address' => 'everything@example.com', 'name' => null]);
    config()->set('mail.return_path', 'bounces@example.com');
    config()->set('mail.mailers.campaigns', ['transport' => 'array']);

    $receipt = app(MailgunDriver::class)->send(outgoing());
    app(MailgunDriver::class)->send(new OutgoingMessage(
        uuid: 'x', to: 'reader@example.org', fromEmail: 'news@news.example.com', fromName: null, replyTo: null, subject: '',
        html: '<p>Hi</p>', text: 'Hi', unsubscribeUrl: 'https://app.example.com/campaigns/u/abc', tag: 't', trackOpens: true, trackClicks: true,
    ));

    /** @var list<Email> $sent */
    $sent = Mail::mailer('campaigns')->getSymfonyTransport()->messages()->map(fn (SentMessage $message): Email => $message->getOriginalMessage())->all();

    config()->set('mail.mailers.local', ['transport' => 'log']);
    config()->set('campaigns.mail.mailer', 'local');
    $logged = app(MailgunDriver::class)->send(outgoing());

    expect($receipt->providerMessageId)->not->toBe('')
        ->and($receipt->providerMessageId)->not->toContain('<')
        ->and($logged->providerMessageId)->not->toBe('')
        ->and($sent[0]->getHeaders()->get('List-Unsubscribe')?->getBodyAsString())->toBe('<https://app.example.com/campaigns/u/abc>')
        ->and($sent[0]->getHeaders()->get('o:tracking-opens')?->getBodyAsString())->toBe('no')
        ->and($sent[0]->getTextBody())->toBe('Hello')
        ->and(array_map(fn (Address $address): string => $address->getAddress(), $sent[0]->getReplyTo()))->toBe(['help@example.com'])
        ->and($sent[0]->getHeaders()->has('Return-Path'))->toBeFalse()
        ->and($sent[1]->getReplyTo())->toBe([])
        ->and($sent[1]->getSubject())->toBe('');
});

it('has its mailer built with time limits, set as the package registers, unless the app set its own', function (): void {
    $seen = [];
    Mail::extend('mailgun', function (array $config) use (&$seen): MailgunApiTransport {
        $seen[] = $config['client'] ?? null;

        return new MailgunApiTransport('key-test', 'news.example.com', 'eu', new MockHttpClient(fn (): MockResponse => new MockResponse('{"id":"<1@news.example.com>","message":"Queued. Thank you."}', ['http_code' => 200])));
    });
    config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-test', 'domain' => 'news.example.com']);
    config()->set('mail.mailers.slow', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-test', 'domain' => 'news.example.com', 'client' => ['timeout' => 90]]);
    config()->set('mail.mailers.other', ['transport' => 'log']);
    $provider = new CampaignsServiceProvider(app());

    $provider->packageRegistered();
    app(MailgunDriver::class)->send(outgoing());

    config()->set('campaigns.mail.mailer', 'slow');
    $provider->packageRegistered();
    app(MailgunDriver::class)->send(outgoing());

    config()->set('campaigns.mail.mailer', 'other');
    $provider->packageRegistered();

    expect($seen)->toBe([MailgunDriver::CLIENT_LIMITS, ['timeout' => 90]])
        ->and(MailgunDriver::CLIENT_LIMITS)->toBe(['timeout' => 10, 'max_duration' => 30])
        ->and(config('mail.mailers.other'))->toBe(['transport' => 'log']);
});

it('reports a send it can\'t confirm as unclear: a listener that stopped it, or one that failed after it', function (): void {
    Exceptions::fake();
    config()->set('mail.mailers.campaigns', ['transport' => 'array']);

    Event::listen(MessageSending::class, fn (): bool => false);
    $stopped = sendFailure(fn () => app(MailgunDriver::class)->send(outgoing()));

    Event::forget(MessageSending::class);
    Event::listen(MessageSent::class, fn () => throw new RuntimeException('A listener of the app failed.'));
    $afterwards = sendFailure(fn () => app(MailgunDriver::class)->send(outgoing()));

    expect($stopped->failure)->toBe(SendFailure::Unclear)
        ->and($afterwards->failure)->toBe(SendFailure::Unclear)
        ->and($afterwards->getMessage())->toContain('RuntimeException')
        ->and($afterwards->getPrevious())->toBeNull();

    Exceptions::assertReported(RuntimeException::class);
});

it('tells what a failure means: still being tried, a hard or soft bounce, a suppression, or nothing against the address', function (array $changes, ?DeliveryFailure $failure): void {
    config()->set('campaigns.drivers.mailgun.webhook_signing_key', 'webhook-signing-key');
    $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['event-data' => mailgunEvent('permanent-failure', $changes)]));

    expect(app(MailgunDriver::class)->parseWebhook($request)[0]->failure)->toBe($failure);
})->with([
    // The documented sample: a permanent bounce, its type hard.
    'a hard bounce' => [[], DeliveryFailure::HardBounce],
    'a bounce with no type' => [['delivery-status' => ['bounce-type' => null]], DeliveryFailure::HardBounce],
    'a bounce whose type is soft' => [['delivery-status' => ['bounce-type' => 'soft']], DeliveryFailure::SoftBounce],
    'a bounce type of hard' => [['reason' => 'generic'], DeliveryFailure::HardBounce],
    'given up on after retries' => [['reason' => 'old', 'delivery-status' => ['bounce-type' => null]], DeliveryFailure::SoftBounce],
    'a bounce type of soft' => [['reason' => 'generic', 'delivery-status' => ['bounce-type' => 'soft']], DeliveryFailure::SoftBounce],
    'the servers unreachable, given up on' => [['reason' => 'generic', 'delivery-status' => ['code' => 612, 'bounce-type' => null]], DeliveryFailure::SoftBounce],
    'the servers unreachable, still being tried' => [['severity' => 'internal', 'delivery-status' => ['code' => 612]], DeliveryFailure::Deferred],
    'Mailgun\'s own connection limit' => [['reason' => 'generic', 'delivery-status' => ['code' => 611]], DeliveryFailure::SenderBlocked],
    'Mailgun\'s own connection limit, still being tried' => [['severity' => 'internal', 'delivery-status' => ['code' => 611]], DeliveryFailure::SenderDeferred],
    'still being tried' => [['severity' => 'temporary'], DeliveryFailure::Deferred],
    'the sender blocked' => [['reason' => 'espblock'], DeliveryFailure::SenderBlocked],
    'the sender blocked for now' => [['severity' => 'temporary', 'reason' => 'espblock'], DeliveryFailure::SenderDeferred],
    'on the bounce list' => [['reason' => 'suppress-bounce'], DeliveryFailure::SuppressedBounce],
    'on the complaint list' => [['reason' => 'suppress-complaint'], DeliveryFailure::SuppressedComplaint],
    'on the unsubscribe list' => [['reason' => 'suppress-unsubscribe'], DeliveryFailure::SuppressedUnsubscribe],
    'any other permanent failure' => [['reason' => 'generic', 'delivery-status' => ['bounce-type' => null]], DeliveryFailure::Other],
    'no failure at all' => [['event' => 'delivered'], null],
]);

it('keeps a final failure\'s enhanced code, and says when it means the recipient\'s domain takes no mail', function (array $changes, ?string $status, bool $noMail): void {
    config()->set('campaigns.drivers.mailgun.webhook_signing_key', 'webhook-signing-key');
    $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['event-data' => mailgunEvent('permanent-failure', $changes)]));
    $feedback = app(MailgunDriver::class)->parseWebhook($request)[0];

    expect($feedback->enhancedStatus)->toBe($status)->and($feedback->noMail)->toBe($noMail);
})->with([
    'no such mailbox' => [['delivery-status' => ['enhanced-code' => '5.1.1']], '5.1.1', false],
    'no mail server, Mailgun\'s own code' => [['reason' => 'generic', 'delivery-status' => ['code' => 498, 'bounce-type' => 'soft', 'enhanced-code' => null]], null, true],
    'no such domain' => [['delivery-status' => ['enhanced-code' => '5.1.2']], '5.1.2', true],
    'a null MX' => [['delivery-status' => ['code' => 556, 'enhanced-code' => '5.1.10']], '5.1.10', true],
    'no route to it' => [['delivery-status' => ['enhanced-code' => '5.4.4']], '5.4.4', true],
    'still being tried' => [['severity' => 'temporary', 'delivery-status' => ['enhanced-code' => '5.4.4']], '5.4.4', false],
    'a delivery' => [['event' => 'delivered', 'delivery-status' => ['enhanced-code' => '2.0.0']], null, false],
]);

describe('reading Mailgun\'s logs and suppressions', function (): void {
    beforeEach(function (): void {
        Http::preventStrayRequests();
        config()->set('campaigns.drivers.mailgun.api_key', 'key-reader');
        config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-sending', 'domain' => 'news.example.com', 'endpoint' => 'api.eu.mailgun.net']);
    });

    it('looks a message up by its uuid in the Logs API, page by page, keeping only its own events', function (): void {
        $this->freezeTime();
        $uuid = (string) Str::uuid();
        $posted = [];

        Http::fake(function (ClientRequest $request) use (&$posted, $uuid): PromiseInterface {
            $posted[] = $request;

            return Http::response(match ($request['pagination']['token'] ?? null) {
                null => mailgunLogs([
                    mailgunLogItem('accepted', ['user-variables' => ['campaign-message' => strtoupper($uuid)]]),
                    // Another email's event a looser filter let through.
                    mailgunLogItem('delivered', ['id' => 'other-email', 'user-variables' => ['campaign-message' => (string) Str::uuid()]]),
                ], 'page-2'),
                default => mailgunLogs([mailgunLogItem('delivered', ['user-variables' => ['campaign-message' => $uuid]])], 'page-2'),
            });
        });

        $events = app(MailgunDriver::class)->eventsForMessage($uuid, now()->subHour());

        expect($events)->toHaveCount(2)
            ->and($events[0]->type)->toBe(FeedbackType::Accepted)
            ->and($events[0]->occurredAt->format('Y-m-d H:i:s.v'))->toBe(Carbon::createFromTimestampUTC(mailgunEvent('accepted')['timestamp'])->format('Y-m-d H:i:s.v'))
            ->and($events[0]->replayKey)->toBeNull()
            ->and($events[1]->type)->toBe(FeedbackType::Delivered)
            ->and($events[1]->messageUuid)->toBe($uuid)
            // The second page named itself as the next: no third request.
            ->and($posted)->toHaveCount(2)
            ->and($posted[0]->url())->toBe('https://api.eu.mailgun.net/v1/analytics/logs')
            ->and($posted[0]->method())->toBe('POST')
            ->and($posted[0]->header('Authorization'))->toBe(['Basic '.base64_encode('api:key-reader')])
            ->and($posted[0]->data())->toBe([
                'start' => now()->subHour()->utc()->toRfc2822String(),
                'end' => now()->utc()->toRfc2822String(),
                'events' => ['accepted', 'delivered', 'failed', 'unsubscribed', 'complained'],
                'filter' => ['AND' => [['attribute' => 'user_variables', 'comparator' => 'contains', 'values' => [['label' => $uuid, 'value' => $uuid]]]]],
                'pagination' => ['sort' => 'timestamp:asc', 'limit' => 100],
            ])
            ->and($posted[1]['pagination'])->toBe(['sort' => 'timestamp:asc', 'limit' => 100, 'token' => 'page-2']);
    });

    it('tells nothing about a message whose lookup leaves pages unread', function (): void {
        $page = 0;

        // A filter matching far more than the one email: page after page of
        // others' events.
        Http::fake(function () use (&$page): PromiseInterface {
            $page++;

            return Http::response(mailgunLogs([mailgunLogItem('delivered', ['id' => "other-{$page}", 'user-variables' => ['campaign-message' => (string) Str::uuid()]])], "page-{$page}"));
        });

        expect(app(MailgunDriver::class)->eventsForMessage((string) Str::uuid(), now()->subHour()))->toBeNull()
            ->and($page)->toBe(5);
    });

    it('replays a domain\'s events oldest first from no further back than the logs reach, and asks nothing for an empty period', function (): void {
        $this->freezeTime();
        $posted = [];

        Http::fake(function (ClientRequest $request) use (&$posted): PromiseInterface {
            $posted[] = $request->data();

            return Http::response(count($posted) === 1 ? mailgunLogs([mailgunLogItem('delivered')], 'next') : mailgunLogs([], 'next'));
        });

        $provider = app(MailgunDriver::class);
        $events = $provider->eventsBetween('news.example.com', now()->subDays(30), now()->subMinutes(30));

        // Lazy: nothing is asked until the events are read.
        expect($posted)->toBe([])
            ->and(iterator_to_array($events, false))->toHaveCount(1)
            ->and($posted)->toHaveCount(2)
            ->and($posted[0]['start'])->toBe(now()->subDays(5)->addMinute()->utc()->toRfc2822String())
            ->and($posted[0]['end'])->toBe(now()->subMinutes(30)->utc()->toRfc2822String())
            ->and($posted[0]['filter'])->toBe(['AND' => [['attribute' => 'domain', 'comparator' => '=', 'values' => [['label' => 'news.example.com', 'value' => 'news.example.com']]]]])
            // Every type the package reads but accepted, which the others prove.
            ->and($posted[0]['events'])->toBe(['delivered', 'failed', 'unsubscribed', 'complained'])
            ->and($provider->logDays())->toBe(5);

        config()->set('campaigns.drivers.mailgun.log_days', 30);

        expect(iterator_to_array($provider->eventsBetween('news.example.com', now(), now()->subMinute())))->toBe([])
            ->and($posted)->toHaveCount(2)
            ->and($provider->logDays())->toBe(30);
    });

    it('reads the app\'s other mail as deliveries with their recipient, one address\'s alone when asked, leaving out test mode and the package\'s own emails', function (): void {
        $this->freezeTime();
        $posted = [];

        Http::fake(function (ClientRequest $request) use (&$posted): PromiseInterface {
            $posted[] = $request->data();

            return Http::response(mailgunLogs([
                mailgunLogItem('delivered', ['recipient' => 'Reader@Example.org']),
                mailgunLogItem('permanent-failure', ['recipient' => 'gone@example.org', 'delivery-status' => ['code' => 550, 'bounce-type' => 'hard', 'enhanced-code' => '5.1.1']]),
                mailgunLogItem('permanent-failure', ['recipient' => 'nomx@example.org', 'delivery-status' => ['code' => 498, 'enhanced-code' => '']]),
                mailgunLogItem('temporary-failure', ['recipient' => 'later@example.org']),
                mailgunLogItem('delivered', ['recipient' => 'staging@example.org', 'flags' => ['is-test-mode' => true]]),
                mailgunLogItem('delivered', ['recipient' => 'campaign@example.org', 'user-variables' => ['campaign-message' => (string) Str::uuid()]]),
                mailgunLogItem('delivered', ['recipient' => 'test@example.org', 'user-variables' => ['campaign-test' => (string) Str::uuid()]]),
                mailgunLogItem('delivered', ['recipient' => '']),
            ]));
        });

        $provider = app(MailgunDriver::class);
        $read = iterator_to_array($provider->deliveriesBetween('mg.example.com', now()->subDays(30), now()), false);

        iterator_to_array($provider->deliveriesBetween('mg.example.com', now()->subDay(), now(), 'reader@example.org'), false);

        expect(array_map(fn (Delivery $delivery): array => [$delivery->recipient, $delivery->delivered, $delivery->final, $delivery->failure, $delivery->enhancedStatus, $delivery->noMail, $delivery->ignored], $read))->toBe([
            ['Reader@Example.org', true, true, null, null, false, false],
            ['gone@example.org', false, true, DeliveryFailure::HardBounce, '5.1.1', false, false],
            ['nomx@example.org', false, true, DeliveryFailure::HardBounce, null, true, false],
            ['later@example.org', false, false, DeliveryFailure::Deferred, null, false, false],
            // Given, so a long read of them reaches the caller's time limit.
            ['staging@example.org', true, true, null, null, false, true],
            ['campaign@example.org', true, true, null, null, false, true],
            ['test@example.org', true, true, null, null, false, true],
        ])
            ->and($posted[0]['events'])->toBe(['delivered', 'failed'])
            ->and($posted[0]['start'])->toBe(now()->subDays(5)->addMinute()->utc()->toRfc2822String())
            ->and($posted[0]['filter'])->toBe(['AND' => [['attribute' => 'domain', 'comparator' => '=', 'values' => [['label' => 'mg.example.com', 'value' => 'mg.example.com']]]]])
            ->and($posted[1]['filter']['AND'][1])->toBe(['attribute' => 'recipient', 'comparator' => '=', 'values' => [['label' => 'reader@example.org', 'value' => 'reader@example.org']]])
            ->and($provider->deliveryDays())->toBe(5);
    });

    it('reads a log item as the webhook\'s event: its ISO time, its variables as a string, and drops an open or a click', function (): void {
        $docs = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Mailgun/logs.json'), true);

        Http::fake(['*' => Http::response(mailgunLogs([
            $docs['items'][0],
            mailgunLogItem('clicked', ['user-variables' => ['campaign-message' => 'abc']]),
            mailgunLogItem('opened', ['user-variables' => ['campaign-message' => 'abc']]),
            mailgunLogItem('delivered', ['user-variables' => ['campaign-message' => 'abc']]),
        ]))]);

        [$failure, $delivered] = iterator_to_array(app(MailgunDriver::class)->eventsBetween('news.example.com', now()->subHour(), now()), false);

        expect($failure->providerEventId)->toBe('JDhSWf9mT5OFxCkZfpDU5d')
            ->and($failure->type)->toBe(FeedbackType::Failed)
            ->and($failure->occurredAt->toIso8601ZuluString('millisecond'))->toBe('2024-07-08T16:30:18.530Z')
            ->and($failure->code)->toBe(680)
            ->and($failure->messageUuid)->toBeNull()
            ->and($delivered->type)->toBe(FeedbackType::Delivered)
            ->and($delivered->messageUuid)->toBe('abc');
    });

    it('reads every suppression list to its end, scrubbing addresses from the reasons, and never follows a page off Mailgun\'s API', function (): void {
        $docs = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Mailgun/bounces.json'), true);
        $base = 'https://api.eu.mailgun.net/v3/news.example.com';
        $asked = [];

        Http::fake(function (ClientRequest $request) use (&$asked, $docs, $base): PromiseInterface {
            $asked[] = $request->url();

            return Http::response(match ($request->url()) {
                "{$base}/bounces?limit=1000" => [
                    'items' => [...$docs['items'], ['address' => 'b@example.org', 'code' => 550, 'error' => 'Mailbox b@example.org unknown', 'created_at' => 'not a date'], ['code' => '550']],
                    'paging' => ['next' => "{$base}/bounces?page=next&address=b%40example.org"],
                ],
                "{$base}/bounces?page=next&address=b%40example.org" => ['items' => [], 'paging' => ['next' => "{$base}/bounces?page=next&address=b%40example.org"]],
                "{$base}/complaints?limit=1000" => ['items' => [['address' => 'c@example.org', 'created_at' => 'Thu, 11 Dec 2025 01:49:40 UTC']], 'paging' => ['next' => "{$base}/complaints?limit=1000"]],
                default => ['items' => [
                    ['address' => 'u@example.org', 'tags' => ['*']],
                    // Unsubscribed from one tag only, which no campaign carries.
                    ['address' => 'tag@example.org', 'tags' => ['spring-sale']],
                ], 'paging' => ['next' => 'https://elsewhere.example.com/unsubscribes?page=next']],
            });
        });

        $read = [];
        $exception = null;

        try {
            foreach (app(MailgunDriver::class)->suppressions('news.example.com') as $suppression) {
                $read[] = $suppression;
            }
        } catch (CampaignsException $exception) {
        }

        expect(array_map(fn (Suppression $s): array => [$s->email, $s->type, $s->since?->toIso8601String(), $s->reason], $read))->toBe([
            ['foo@bar.com', SuppressionType::Bounce, '2025-12-11T01:49:40+00:00', '550 No such mailbox'],
            ['b@example.org', SuppressionType::Bounce, null, '550 Mailbox [address] unknown'],
            // A page naming itself as the next ends the list.
            ['c@example.org', SuppressionType::Complaint, '2025-12-11T01:49:40+00:00', null],
            ['u@example.org', SuppressionType::Unsubscribe, null, null],
        ])
            ->and($exception?->getMessage())->toContain('away from its API')
            ->and($asked)->toHaveCount(4)
            ->each->toStartWith('https://api.eu.mailgun.net/');
    });

    it('looks one address up on each list, a 404 meaning it isn\'t there once the domain is known', function (): void {
        Http::fake([
            'api.eu.mailgun.net/v3/domains/news.example.com' => Http::response(['domain' => ['name' => 'news.example.com']]),
            'api.eu.mailgun.net/v3/news.example.com/bounces/a%2Bb%40example.org' => Http::response(['address' => 'a+b@example.org', 'code' => '550', 'error' => 'No such mailbox', 'created_at' => 'Thu, 11 Dec 2025 01:49:40 UTC']),
            'api.eu.mailgun.net/v3/news.example.com/complaints/a%2Bb%40example.org' => Http::response(['message' => 'No spam complaints found for this address'], 404),
            'api.eu.mailgun.net/v3/news.example.com/unsubscribes/a%2Bb%40example.org' => Http::response(['address' => 'a+b@example.org', 'tags' => ['*'], 'created_at' => 'Thu, 11 Dec 2025 01:49:40 UTC']),
            'api.eu.mailgun.net/v3/domains/elsewhere.example.com' => Http::response(['message' => 'Domain not found'], 404),
        ]);

        $held = app(MailgunDriver::class)->suppressionsFor('news.example.com', 'a+b@example.org');

        expect(array_map(fn (Suppression $s): SuppressionType => $s->type, $held))->toBe([SuppressionType::Bounce, SuppressionType::Unsubscribe])
            ->and($held[0]->email)->toBe('a+b@example.org')
            ->and(fn (): array => app(MailgunDriver::class)->suppressionsFor('elsewhere.example.com', 'a+b@example.org'))
            ->toThrow(CampaignsException::class, 'Mailgun has no domain elsewhere.example.com');
    });

    it('asks for the marketing domain by the Mailgun domain the campaigns mailer sends through', function (): void {
        config()->set('campaigns.mail.domain', 'example.com');
        config()->set('mail.mailers.campaigns.domain', 'mg.example.com');
        Http::fake(fn (ClientRequest $request): PromiseInterface => Http::response(str_contains($request->url(), '/domains/') ? ['domain' => []] : mailgunLogs([]), str_contains($request->url(), '/bounces/') || str_contains($request->url(), '/complaints/') || str_contains($request->url(), '/unsubscribes/') ? 404 : 200));

        app(MailgunDriver::class)->suppressionsFor('example.com', 'a@example.org');
        iterator_to_array(app(MailgunDriver::class)->suppressions('example.com'));
        iterator_to_array(app(MailgunDriver::class)->eventsBetween('example.com', now()->subHour(), now()));
        iterator_to_array(app(MailgunDriver::class)->eventsBetween('other.example.org', now()->subHour(), now()));
        // An evidence domain is named as Mailgun knows it, the marketing domain too.
        iterator_to_array(app(MailgunDriver::class)->deliveriesBetween('example.com', now()->subHour(), now()));

        $domain = fn (ClientRequest $request): mixed => data_get($request->data(), 'filter.AND.0.values.0.value');

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.eu.mailgun.net/v3/mg.example.com/bounces/a%40example.org');
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.eu.mailgun.net/v3/mg.example.com/unsubscribes?limit=1000');
        Http::assertSent(fn (ClientRequest $request): bool => $domain($request) === 'mg.example.com');
        Http::assertSent(fn (ClientRequest $request): bool => $domain($request) === 'other.example.org');
        $deliveries = fn (ClientRequest $request): bool => data_get($request->data(), 'events') === ['delivered', 'failed'];

        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/v3/example.com/') || ($domain($request) === 'example.com' && ! $deliveries($request)));
        Http::assertSent(fn (ClientRequest $request): bool => $deliveries($request) && $domain($request) === 'example.com');
    });

    it('reads from the region the config names, else the campaigns mailer\'s, else Laravel\'s Mailgun service\'s, else the US', function (array $config, string $host): void {
        foreach ($config as $key => $value) {
            config()->set($key, $value);
        }

        Http::fake(fn (ClientRequest $request): PromiseInterface => Http::response([], str_contains($request->url(), '/domains/') ? 200 : 404));

        app(MailgunDriver::class)->suppressionsFor('news.example.com', 'a@example.org');

        Http::assertSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), "https://{$host}/v3/"));
    })->with([
        'the config' => [['campaigns.drivers.mailgun.endpoint' => 'https://api.mailgun.net/'], 'api.mailgun.net'],
        'the mailer' => [[], 'api.eu.mailgun.net'],
        'the service' => [['mail.mailers.campaigns' => ['transport' => 'mailgun', 'scheme' => 'api'], 'services.mailgun.endpoint' => 'api.eu.mailgun.net'], 'api.eu.mailgun.net'],
        'Symfony\'s default' => [['mail.mailers.campaigns.endpoint' => 'default'], 'api.mailgun.net'],
        'none' => [['mail.mailers.campaigns' => ['transport' => 'mailgun', 'secret' => 'key']], 'api.mailgun.net'],
        // A secret left empty means the mailer's own settings, never the
        // service's, which sending refuses to borrow too.
        'the mailer, its secret unset' => [['mail.mailers.campaigns.secret' => null, 'services.mailgun.endpoint' => 'api.mailgun.net'], 'api.eu.mailgun.net'],
    ]);

    it('refuses to read without a reading key, and fails without the address it asked for or Mailgun\'s answer', function (Closure $answer, string $says): void {
        Http::fake(['*' => $answer]);

        $read = fn (): array => app(MailgunDriver::class)->suppressionsFor('news.example.com', 'person@example.org');
        $exception = null;

        try {
            $read();
        } catch (CampaignsException $exception) {
        }

        expect($exception?->getMessage())->toContain($says)
            ->not->toContain('person')
            ->and($exception?->getPrevious())->toBeNull();

        config()->set('campaigns.drivers.mailgun.api_key', '');
        Http::fake(fn (): never => throw new RuntimeException('A request went out.'));

        expect($read)->toThrow(CampaignsException::class, 'CAMPAIGNS_MAILGUN_API_KEY');
    })->with([
        'a refused key' => [fn (): PromiseInterface => Http::response(['message' => 'Invalid private key for person@example.org'], 401), 'Mailgun answered 401'],
        'a lost connection' => [fn (): never => throw new ConnectionException('cURL error 7 for https://api.eu.mailgun.net/v3/news.example.com/bounces/person%40example.org'), 'couldn\'t be reached (ConnectionException)'],
        'an answer that isn\'t JSON' => [fn (): PromiseInterface => Http::response('<html>person@example.org</html>'), 'couldn\'t be read'],
    ]);
});

describe('reading Mailgun\'s metrics', function (): void {
    beforeEach(function (): void {
        Http::preventStrayRequests();
        config()->set('campaigns.drivers.mailgun.api_key', 'key-reader');
        config()->set('campaigns.mail.from', ['address' => 'news@example.com', 'name' => 'Example News']);
        config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-sending', 'domain' => 'news.example.com', 'endpoint' => 'api.eu.mailgun.net']);
    });

    it('reads a domain\'s days with explicit times inside the period, keeping only its days', function (): void {
        $this->travelTo(Carbon::parse('2026-02-03 14:30:00', 'UTC'));
        $answer = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Mailgun/metrics.json'), true);
        $posted = [];

        Http::fake(function (ClientRequest $request) use (&$posted, &$answer): PromiseInterface {
            $posted[] = $request;

            return Http::response($answer);
        });

        // Mailgun rounds the start down to its day and answers that day too:
        // the day before the period is dropped.
        $metrics = app(MailgunDriver::class)->domainMetrics('example.com', now()->subDay(), now());

        expect($metrics->days)->toBe([
            '2026-02-02' => ['sent' => 340, 'forwarded' => 0, 'hard_bounces' => 3, 'complaints' => 1, 'unsubscribes' => 2],
            '2026-02-03' => ['sent' => 75, 'forwarded' => 1, 'hard_bounces' => 0, 'complaints' => 0, 'unsubscribes' => 0],
        ])
            ->and($metrics->totals())->toBe(['sent' => 415, 'forwarded' => 1, 'hard_bounces' => 3, 'complaints' => 1, 'unsubscribes' => 2])
            ->and($posted[0]->url())->toBe('https://api.eu.mailgun.net/v1/analytics/metrics')
            ->and($posted[0]->header('Authorization'))->toBe(['Basic '.base64_encode('api:key-reader')])
            // Explicit times, the end now rather than the next day's first
            // instant, which Mailgun would read as a whole extra day; the
            // marketing domain asked for by the domain its mailer sends
            // through.
            ->and($posted[0]->data())->toBe([
                'start' => 'Mon, 02 Feb 2026 14:30:00 +0000',
                'end' => 'Tue, 03 Feb 2026 14:30:00 +0000',
                'resolution' => 'day',
                'dimensions' => ['time'],
                'metrics' => ['accepted_outgoing_count', 'accepted_incoming_count', 'hard_bounces_count', 'complained_count', 'unsubscribed_count'],
                'filter' => ['AND' => [['attribute' => 'domain', 'comparator' => '=', 'values' => [['label' => 'news.example.com', 'value' => 'news.example.com']]]]],
                'include_aggregates' => false,
            ]);

        // A day Mailgun leaves out counts 0; a rate it gives as a string, or
        // a count it doesn't, is never read as a number of emails.
        unset($answer['items'][1]);
        $answer['items'][2]['metrics'] = ['accepted_outgoing_count' => '75', 'hard_bounces_count' => 'n/a', 'delivered_rate' => '0.9070'];

        expect(app(MailgunDriver::class)->domainMetrics('other.example.org', now()->subDays(2), now())->days)->toBe([
            '2026-02-01' => ['sent' => 120, 'forwarded' => 4, 'hard_bounces' => 2, 'complaints' => 0, 'unsubscribes' => 1],
            '2026-02-02' => ['sent' => 0, 'forwarded' => 0, 'hard_bounces' => 0, 'complaints' => 0, 'unsubscribes' => 0],
            '2026-02-03' => ['sent' => 75, 'forwarded' => 0, 'hard_bounces' => 0, 'complaints' => 0, 'unsubscribes' => 0],
        ])
            ->and($posted[1]['filter']['AND'][0]['values'][0]['value'])->toBe('other.example.org');
    });

    it('fails without Mailgun\'s answer when the metrics can\'t be read', function (): void {
        Http::fake(['*' => Http::response(['message' => 'Invalid private key'], 401)]);

        expect(fn (): mixed => app(MailgunDriver::class)->domainMetrics('example.com', now()->subDay(), now()))
            ->toThrow(CampaignsException::class, 'Mailgun answered 401 when its logs, suppressions or metrics were read. campaigns.drivers.mailgun.api_key must be an account API key');
    });
});

describe('reading Mailgun\'s usage', function (): void {
    beforeEach(function (): void {
        Http::preventStrayRequests();
        config()->set('campaigns.drivers.mailgun.api_key', 'key-reader');
        config()->set('campaigns.mail.from', ['address' => 'news@example.com', 'name' => 'Example News']);
        // The region the config names changes nothing: the plan covers both.
        config()->set('campaigns.drivers.mailgun.endpoint', 'api.eu.mailgun.net');
    });

    it('sums both regions\' processed emails this UTC month, read a day at a time with explicit times inside it', function (): void {
        $this->travelTo(Carbon::parse('2026-11-23 16:40:27', 'UTC'));
        config()->set('campaigns.drivers.mailgun.monthly_included', '50000');
        $requests = [];

        Http::fake(function (ClientRequest $request, array $options) use (&$requests): PromiseInterface {
            $requests[] = [$request, $options];
            $us = str_starts_with($request->url(), 'https://api.mailgun.net/');

            return Http::response(['items' => $us
                ? [mailgunMetricsDay(Carbon::parse('2026-11-01'), ['processed_count' => 200]), mailgunMetricsDay(Carbon::parse('2026-11-23'), ['processed_count' => 3])]
                // Mailgun rounds to days: one outside the month is dropped,
                // as is a count that isn't one.
                : [mailgunMetricsDay(Carbon::parse('2026-10-31'), ['processed_count' => 9999]), mailgunMetricsDay(Carbon::parse('2026-11-02'), ['processed_count' => 23894]), mailgunMetricsDay(Carbon::parse('2026-11-03'), ['processed_count' => 'n/a']), ['metrics' => ['processed_count' => 5]]],
            ]);
        });

        $usage = app(MailgunDriver::class)->usage();

        expect(array_map(fn (array $sent): string => $sent[0]->url(), $requests))->toBe(['https://api.mailgun.net/v1/analytics/metrics', 'https://api.eu.mailgun.net/v1/analytics/metrics'])
            ->and($requests[0][0]->header('Authorization'))->toBe(['Basic '.base64_encode('api:key-reader')])
            ->and($requests[0][0]->data())->toBe([
                'start' => 'Sun, 01 Nov 2026 00:00:00 +0000',
                'end' => 'Mon, 23 Nov 2026 16:40:27 +0000',
                'resolution' => 'day',
                'dimensions' => ['time'],
                'metrics' => ['processed_count'],
                'include_aggregates' => false,
            ])
            ->and($requests[1][0]->data())->toBe($requests[0][0]->data())
            ->and($requests[0][1])->toMatchArray(['timeout' => 10, 'connect_timeout' => 10])
            ->and($usage->period)->toBe(Usage::MONTH)
            ->and($usage->from->toIso8601String())->toBe('2026-11-01T00:00:00+00:00')
            ->and($usage->to->toIso8601String())->toBe('2026-11-23T16:40:27+00:00')
            ->and($usage->sent)->toBe(24097)
            ->and($usage->allowance)->toBe(50000)
            ->and($usage->left())->toBe(25903)
            ->and($usage->enforced)->toBeFalse()
            ->and($usage->perSecond)->toBeNull()
            ->and($usage->notes)->toBe([]);
    });

    it('reads the month from its first instant on its first day, and says when the plan\'s volume isn\'t set or can\'t be read', function (mixed $included, string $says): void {
        $this->travelTo(Carbon::parse('2026-12-01 00:20:00', 'UTC'));
        config()->set('campaigns.drivers.mailgun.monthly_included', $included);
        Http::fake(['*' => Http::response(['items' => [mailgunMetricsDay(Carbon::parse('2026-11-30'), ['processed_count' => 40000]), mailgunMetricsDay(Carbon::parse('2026-12-01'), ['processed_count' => 4])]])]);

        $usage = app(MailgunDriver::class)->usage();

        expect($usage->sent)->toBe(8)
            ->and($usage->from->toIso8601String())->toBe('2026-12-01T00:00:00+00:00')
            ->and($usage->allowance)->toBeNull()
            ->and($usage->notes)->toBe(["campaigns.drivers.mailgun.monthly_included (CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED) {$says}, so the emails the Mailgun plan includes each month aren't known and no overage is warned of. See ".Docs::url(MailgunDriver::PAGE).'.']);

        Http::assertSent(fn (ClientRequest $request): bool => $request['start'] === 'Tue, 01 Dec 2026 00:00:00 +0000');
    })->with([
        'unset' => [null, 'isn\'t set'],
        'blank' => ['', 'isn\'t set'],
        'zero' => ['0', 'isn\'t a whole number above 0, such as 50000'],
        'with a separator' => ['50,000', 'isn\'t a whole number above 0, such as 50000'],
        'not a number' => ['fifty thousand', 'isn\'t a whole number above 0, such as 50000'],
    ]);

    it('counts the region it could read, saying which it couldn\'t, and fails only when neither answers', function (): void {
        Http::fake([
            'https://api.mailgun.net/*' => Http::response(['message' => 'Server error for person@example.org'], 500),
            'https://api.eu.mailgun.net/*' => Http::response(['items' => [mailgunMetricsDay(now(), ['processed_count' => 12])]]),
        ]);

        $usage = app(MailgunDriver::class)->usage();

        expect($usage->sent)->toBe(12)
            ->and($usage->notes[0])->toBe('This counts the EU region only: Mailgun\'s US region couldn\'t be read. Mailgun answered 500 when its logs, suppressions or metrics were read.');

        Http::fake(['*' => fn (): never => throw new ConnectionException('cURL error 28 for https://api.eu.mailgun.net/v1/analytics/metrics')]);
        $exception = null;

        try {
            app(MailgunDriver::class)->usage();
        } catch (CampaignsException $exception) {
        }

        expect($exception?->getMessage())->toBe('Mailgun couldn\'t be reached (ConnectionException).')
            ->and($exception?->getPrevious())->toBeNull();

        config()->set('campaigns.drivers.mailgun.api_key', '');

        expect(fn (): mixed => app(MailgunDriver::class)->usage())->toThrow(CampaignsException::class, 'CAMPAIGNS_MAILGUN_API_KEY');
    });
});
