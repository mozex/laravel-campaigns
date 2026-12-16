<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Sending\Drivers;

use Carbon\CarbonInterface;
use Closure;
use Generator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Contracts\Drivers\ChecksMailer;
use Mozex\Campaigns\Contracts\Drivers\ChecksSetup;
use Mozex\Campaigns\Contracts\Drivers\ReadsDeliveries;
use Mozex\Campaigns\Contracts\Drivers\ReadsEvents;
use Mozex\Campaigns\Contracts\Drivers\ReadsMetrics;
use Mozex\Campaigns\Contracts\Drivers\ReadsSuppressions;
use Mozex\Campaigns\Contracts\Drivers\ReadsUsage;
use Mozex\Campaigns\Contracts\Drivers\ReceivesWebhooks;
use Mozex\Campaigns\Contracts\Drivers\SetsUpWebhooks;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\SendFailure;
use Mozex\Campaigns\Enums\SuppressionType;
use Mozex\Campaigns\Mail\CampaignEmail;
use Mozex\Campaigns\Sending\Delivery;
use Mozex\Campaigns\Sending\DomainMetrics;
use Mozex\Campaigns\Sending\Feedback;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Sending\SendFailed;
use Mozex\Campaigns\Sending\SendReceipt;
use Mozex\Campaigns\Sending\Suppression;
use Mozex\Campaigns\Sending\Usage;
use Mozex\Campaigns\Support\Docs;
use Mozex\Campaigns\Support\Sender;
use Mozex\Campaigns\Support\SensitiveData;
use Mozex\Campaigns\Support\WebhookAddress;
use SensitiveParameter;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunApiTransport;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface as HttpClientTransportException;
use Throwable;

/**
 * Sends through Mailgun's HTTP API by way of the app's campaigns mailer
 * (campaigns.mail.mailer), which must use Mailgun's "api" scheme: that
 * transport turns the message's tag, metadata and o: options into the API's
 * own fields, where the MIME and SMTP ones would put them in the email as
 * headers. The log and array mailers are allowed too, for local runs and
 * tests, since they deliver nothing. Its webhooks post to
 * /campaigns/webhooks/mailgun, signed with campaigns.drivers.mailgun's
 * webhook_signing_key; its logs, suppression lists, metrics and usage are
 * read with that block's api_key, since the mailer's sending key can only
 * send. Each of those abilities is on only while its key is set
 * (ChecksSetup), so an app that skips one loses only what it adds. Its
 * config is read on every call, never kept, so a change reaches a driver
 * already built. Mailgun's own open and click tracking is off on every
 * message, and its opened and clicked events are dropped: the package
 * tracks both itself, the same for every driver, so nothing counts twice.
 * The sending domain's webhooks are listed and added through Mailgun's
 * Webhooks API (SetsUpWebhooks): listed with api_key, added with an Admin
 * or Developer key the person gives, which is never kept.
 */
class MailgunDriver implements CampaignDriver, ChecksMailer, ChecksSetup, ReadsDeliveries, ReadsEvents, ReadsMetrics, ReadsSuppressions, ReadsUsage, ReceivesWebhooks, SetsUpWebhooks
{
    use UsesCampaignsMailer;

    /**
     * Its setup page, under docs/.
     */
    public const PAGE = 'getting-started/mailgun.md';

    /**
     * Mailgun took nothing and may take it later: rate limited, or its
     * servers briefly failing. A 504 isn't here: a gateway that timed out
     * may have handed the message on.
     */
    protected const NOT_ACCEPTED = [429, 500, 502, 503];

    /**
     * Mailgun refuses the domain or the account (a wrong key, a disabled or
     * unknown domain), so every message from the domain would fail alike.
     */
    protected const DOMAIN_REFUSED = [401, 403, 404];

    /**
     * How far a webhook's signed timestamp may be from now, in seconds.
     */
    public const WEBHOOK_MAX_AGE = 86400;

    /**
     * The client options a mailgun mailer gets when the app gave it none
     * (DriverManager::boundMailer()): Symfony's HTTP client only times out a
     * connection that goes quiet, so a slow answer could outlast the job
     * sending to it without a total limit below the job's timeout.
     */
    public const CLIENT_LIMITS = ['timeout' => 10, 'max_duration' => 30];

    /**
     * The settings an app's .env.example gets for it (Support\Install).
     */
    public const ENVIRONMENT = ['CAMPAIGNS_MAILGUN_DOMAIN', 'CAMPAIGNS_MAILGUN_SECRET', 'CAMPAIGNS_MAILGUN_ENDPOINT', 'MAILGUN_WEBHOOK_SIGNING_KEY', 'CAMPAIGNS_MAILGUN_API_KEY'];

    /**
     * The campaigns mailer the package writes when the app defines none
     * (DriverManager::writeMailer()): Mailgun's API transport on
     * campaigns.drivers.mailgun's domain (else mail.domain, else the
     * campaigns From address's domain), sending key and region host (else
     * the US one). An unset key is written empty,
     * which mailer() refuses, never left out, which would send through
     * services.mailgun's domain and key, usually the transactional ones.
     *
     * @return array{transport: 'mailgun', scheme: 'api', domain: ?string, secret: string, endpoint: string}
     */
    public static function defaultMailer(Repository $config): array
    {
        $domain = $config->get('campaigns.drivers.mailgun.domain');
        $domain = is_string($domain) && trim($domain) !== '' ? $domain : $config->get('campaigns.mail.domain');

        // Else the campaigns From address's domain, as Sender::domain() reads
        // it; never mail.from's, usually the transactional sender.
        if (! is_string($domain) || trim($domain) === '') {
            $from = $config->get('campaigns.mail.from.address');
            $domain = is_string($from) && str_contains($from, '@') ? substr($from, strrpos($from, '@') + 1) : null;
        }

        $secret = $config->get('campaigns.drivers.mailgun.secret');

        return [
            'transport' => 'mailgun',
            'scheme' => 'api',
            'domain' => is_string($domain) && trim($domain) !== '' ? trim($domain) : null,
            'secret' => is_string($secret) ? trim($secret) : '',
            'endpoint' => static::host($config->get('campaigns.drivers.mailgun.endpoint')) ?? 'api.mailgun.net',
        ];
    }

    /**
     * A region's host as the endpoint settings give it: with or without a
     * scheme and a trailing slash; null for none (or Laravel's "default").
     */
    public static function host(mixed $endpoint): ?string
    {
        $host = is_string($endpoint) ? trim((string) preg_replace('#^https?://#i', '', trim($endpoint)), '/') : '';

        return $host === '' || $host === 'default' ? null : $host;
    }

    /**
     * What an error tracker must never see of this driver's traffic
     * (Support\SensitiveData): its webhook's signature and event-data (the
     * recipient's address and IP), the address in a suppression lookup's
     * path and in a suppression list's next page's address= query, the one
     * a validation asks about, and the API key on every request to either region's API.
     *
     * @return array{webhook: array{body: list<string>}, outgoing: list<array{host: string, path?: string, query?: list<string>, headers?: list<string>, body?: list<string>, response_body?: list<string>}>}
     */
    public static function sensitiveData(): array
    {
        $api = '#(?:^|\.)mailgun\.net$#i';

        return [
            'webhook' => ['body' => ['signature', 'event-data']],
            'outgoing' => [
                ['host' => $api, 'path' => '#^/v3/[^/]+/(?:bounces|complaints|unsubscribes)(?:/(?<secret>[^/]+))?/?$#i', 'query' => ['address']],
                // The Logs API: one address's read names it in the filter,
                // and every answer names each email's recipient.
                ['host' => $api, 'path' => '#^/v1/analytics/logs/?$#i', 'body' => ['filter'], 'response_body' => ['items']],
                // A validation (MailgunValidator) names its address both
                // ways, the answer with what it may have been meant to be.
                ['host' => $api, 'path' => '#^/v4/address/validate/?$#i', 'query' => ['address'], 'body' => [SensitiveData::WHOLE], 'response_body' => [SensitiveData::WHOLE]],
                ['host' => $api, 'headers' => ['Authorization']],
            ],
        ];
    }

    /**
     * Mailgun's event names the package acts on. Both failure webhooks
     * (temporary and permanent) arrive as "failed", their severity telling
     * them apart. Never opened or clicked: Mailgun tracks nothing the
     * package sends.
     */
    protected const EVENT_TYPES = [
        'accepted' => FeedbackType::Accepted,
        'delivered' => FeedbackType::Delivered,
        'failed' => FeedbackType::Failed,
        'unsubscribed' => FeedbackType::Unsubscribed,
        'complained' => FeedbackType::Complained,
    ];

    /**
     * Mailgun's own failure codes that say nothing about the address: 611,
     * its internal connection limit reached.
     */
    protected const NOT_THE_ADDRESS = [611];

    /**
     * Mailgun's code for a recipient whose mail servers it couldn't connect
     * to, which counts as a soft bounce.
     */
    protected const UNREACHABLE = 612;

    /**
     * Mailgun's code for a recipient domain with no mail server ("No MX"),
     * a permanent failure it doesn't retry.
     */
    protected const NO_MX = 498;

    /**
     * The most pages of 100 one message's lookup reads.
     */
    protected const MESSAGE_PAGES = 5;

    /**
     * The Metrics API's counts a domain's day is read from, by the name
     * DomainMetrics gives each.
     */
    protected const METRICS = [
        'accepted_outgoing_count' => 'sent',
        'accepted_incoming_count' => 'forwarded',
        'hard_bounces_count' => 'hard_bounces',
        'complained_count' => 'complaints',
        'unsubscribed_count' => 'unsubscribes',
    ];

    /**
     * Mailgun's regions' API hosts. Each answers the Metrics API for its own
     * region's domains only, while one plan's volume covers both, so the
     * account's usage is read from each and summed.
     */
    protected const REGIONS = [
        'US' => 'api.mailgun.net',
        'EU' => 'api.eu.mailgun.net',
    ];

    /**
     * The seconds one region's usage read may take: an agent waits on it in
     * the overview and the start, resume and speed-up answers.
     */
    protected const USAGE_TIMEOUT = 10;

    /**
     * Mailgun's suppression lists, by their path.
     */
    protected const SUPPRESSION_LISTS = [
        'bounces' => SuppressionType::Bounce,
        'complaints' => SuppressionType::Complaint,
        'unsubscribes' => SuppressionType::Unsubscribe,
    ];

    /**
     * The webhooks the package needs on the sending domain, by Mailgun's
     * webhook names (a failed event arrives through permanent_fail or
     * temporary_fail). Never accepted, which every other event of a message
     * proves, nor opened and clicked, which Mailgun never tracks here.
     */
    public const WEBHOOKS = ['delivered', 'permanent_fail', 'temporary_fail', 'complained', 'unsubscribed'];

    /**
     * The most addresses Mailgun posts one webhook to.
     */
    public const WEBHOOK_ADDRESSES = 3;

    public function missingSetup(string $ability): ?string
    {
        // The mailer's own settings are what the check reads.
        if ($ability === ChecksMailer::class) {
            return null;
        }

        // Listing reads with api_key and adding with a key the person gives,
        // so the ability needs no setting of its own: webhooks() names
        // api_key when it is asked to read with it and it isn't set.
        if ($ability === SetsUpWebhooks::class) {
            return null;
        }

        if ($ability === ReceivesWebhooks::class) {
            return static::filled('webhook_signing_key') ? null : 'campaigns.drivers.mailgun.webhook_signing_key (MAILGUN_WEBHOOK_SIGNING_KEY) holds the webhook signing key from Mailgun\'s webhooks page';
        }

        return static::filled('api_key') ? null : 'campaigns.drivers.mailgun.api_key (CAMPAIGNS_MAILGUN_API_KEY) holds an account API key that may read them';
    }

    /**
     * The campaigns mailer as the next send checks it, built but never
     * sent through.
     */
    public function checkMailer(): void
    {
        $this->mailer();
    }

    public function send(OutgoingMessage $message): SendReceipt
    {
        $mailer = $this->mailer();

        $email = (new CampaignEmail($message))->withSymfonyMessage(function (Email $email): void {
            // Both off on every message, whatever the domain's own tracking
            // setting says: the package wraps the links and adds the pixel
            // itself (the message's trackOpens and trackClicks say whether).
            $email->getHeaders()->addTextHeader('o:tracking-opens', 'no');
            $email->getHeaders()->addTextHeader('o:tracking-clicks', 'no');
        });

        try {
            $sent = $mailer->send($email);
        } catch (HttpTransportException $exception) {
            throw $this->failure($exception);
        } catch (TransportExceptionInterface $exception) {
            // Not chained, and its message not kept: a transport's error can
            // quote the recipient's address.
            throw new SendFailed(SendFailure::Unclear, 'The mailer failed while sending ('.class_basename($exception).'), so the message may have gone.');
        } catch (Throwable $exception) {
            // Anything else, such as an app's MessageSent listener failing
            // after Mailgun took the message, or an answer the transport
            // couldn't read: reported, since it is a bug somewhere, and
            // unclear, since the message may have gone.
            report($exception);

            throw new SendFailed(SendFailure::Unclear, 'The mailer failed while sending ('.class_basename($exception).'), so the message may have gone.');
        }

        $id = trim((string) $sent?->getMessageId(), "<> \t");

        if ($id === '') {
            // A MessageSending listener can stop a message, and a faked
            // mailer records it instead: either way there is no receipt.
            throw new SendFailed(SendFailure::Unclear, 'The mailer gave no message id, so whether the message went is unknown.');
        }

        // Mailgun's answer wraps the id in angle brackets and its events
        // don't, so it is stored bare.
        return new SendReceipt($id);
    }

    /**
     * The HMAC of the signature's timestamp and token, keyed with the
     * account's webhook signing key, against its signature (or, for a
     * subaccount's domain, the parent account's). The signature covers only
     * the timestamp and token, so the token is what stops a replay
     * (RecordFeedbackAction), and a timestamp more than WEBHOOK_MAX_AGE
     * seconds from now is refused: Mailgun retries for about 8 hours and
     * may not sign a retry again.
     *
     * @throws CampaignsException when no signing key is configured, so the
     *                            request answers 500 and Mailgun retries
     *                            while the config is fixed
     */
    public function verifyWebhook(Request $request): bool
    {
        $key = config('campaigns.drivers.mailgun.webhook_signing_key');

        if (! is_string($key) || ! static::filled('webhook_signing_key')) {
            throw new CampaignsException('A Mailgun webhook arrived, but no webhook signing key is configured (campaigns.drivers.mailgun.webhook_signing_key, MAILGUN_WEBHOOK_SIGNING_KEY), so it can\'t be verified.');
        }

        $signature = $request->json('signature');

        if (! is_array($signature)) {
            return false;
        }

        $timestamp = $signature['timestamp'] ?? null;
        $token = $signature['token'] ?? null;

        if (is_int($timestamp)) {
            $timestamp = (string) $timestamp;
        }

        if (! is_string($timestamp) || ! ctype_digit($timestamp) || strlen($timestamp) > 12
            || ! is_string($token) || $token === '' || strlen($token) > 255) {
            return false;
        }

        if (abs(now()->getTimestamp() - (int) $timestamp) > static::WEBHOOK_MAX_AGE) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.$token, $key);

        foreach (['signature', 'parent-signature'] as $field) {
            if (is_string($signature[$field] ?? null) && hash_equals($expected, strtolower($signature[$field]))) {
                return true;
            }
        }

        return false;
    }

    public function parseWebhook(Request $request): array
    {
        $event = $request->json('event-data');
        $token = $request->json('signature.token');

        if (! is_array($event)) {
            return [];
        }

        $feedback = $this->feedback($event, is_string($token) ? $token : null);

        return $feedback === null ? [] : [$feedback];
    }

    /**
     * Read through the Logs API, filtered by the uuid in the message's
     * user-variables. Only events carrying exactly that uuid are returned,
     * so a filter Mailgun read differently can't pass another email's events
     * off as this one's; a message has a handful, so a few pages are read at
     * most, and a lookup that leaves pages unread tells nothing (null).
     */
    public function eventsForMessage(string $messageUuid, CarbonInterface $since): ?array
    {
        $uuid = strtolower($messageUuid);
        $found = [];

        $events = $this->logs(
            [['attribute' => 'user_variables', 'comparator' => 'contains', 'values' => [['label' => $uuid, 'value' => $uuid]]]],
            $since,
            now(),
            static::MESSAGE_PAGES,
        );

        foreach ($events as $feedback) {
            if (strtolower((string) $feedback->messageUuid) === $uuid) {
                $found[] = $feedback;
            }
        }

        // Pages left unread may hold this email's events.
        return $events->getReturn() ? null : $found;
    }

    public function eventsBetween(string $domain, CarbonInterface $from, CarbonInterface $to): iterable
    {
        $domain = $this->mailgunDomain($domain);

        // Without accepted, which every other event of a message proves and
        // which doubles what a busy domain's replay must read; a message
        // whose send ended unclear is looked up with it (eventsForMessage()).
        return $this->logs(
            [['attribute' => 'domain', 'comparator' => '=', 'values' => [['label' => $domain, 'value' => $domain]]]],
            $from,
            $to,
            types: array_values(array_diff(array_keys(static::EVENT_TYPES), ['accepted'])),
        );
    }

    public function logDays(): int
    {
        return max(1, (int) config('campaigns.drivers.mailgun.log_days', 5));
    }

    /**
     * The Logs API's delivered and failed events of every email sent
     * through the domain, campaigns' or not. One sent in test mode never
     * left Mailgun, so it proves nothing (a staging app may send through the
     * same domain so).
     */
    public function deliveriesBetween(string $domain, CarbonInterface $from, CarbonInterface $to, #[SensitiveParameter] ?string $recipient = null): iterable
    {
        // As given: an evidence domain is named as Mailgun knows it.
        $filter = [['attribute' => 'domain', 'comparator' => '=', 'values' => [['label' => $domain, 'value' => $domain]]]];

        if ($recipient !== null) {
            $filter[] = ['attribute' => 'recipient', 'comparator' => '=', 'values' => [['label' => $recipient, 'value' => $recipient]]];
        }

        return $this->logs($filter, $from, $to, types: ['delivered', 'failed'], map: fn (array $item): ?Delivery => $this->delivery($item));
    }

    public function deliveryDays(): int
    {
        return $this->logDays();
    }

    /**
     * Mailgun's bounce, complaint and unsubscribe lists for the domain, each
     * read in pages of 1,000 to its end (an empty page).
     */
    public function suppressions(string $domain): iterable
    {
        $domain = $this->mailgunDomain($domain);

        foreach (static::SUPPRESSION_LISTS as $list => $type) {
            $url = $this->apiBase().'/v3/'.rawurlencode($domain).'/'.$list.'?limit=1000';
            $seen = [];

            while (! isset($seen[$url])) {
                $seen[$url] = true;
                $json = $this->read('GET', $url);
                $items = is_array($json['items'] ?? null) ? $json['items'] : [];

                if ($items === []) {
                    break;
                }

                foreach ($items as $item) {
                    $suppression = is_array($item) ? $this->suppression($item, $type) : null;

                    if ($suppression !== null) {
                        yield $suppression;
                    }
                }

                $url = $this->nextPage(data_get($json, 'paging.next'));
            }
        }
    }

    /**
     * The domain is checked first: Mailgun answers 404 for a domain the key
     * or region can't see as it does for an address no list holds, which
     * would read as "not held".
     */
    public function suppressionsFor(string $domain, string $email): array
    {
        $domain = $this->mailgunDomain($domain);

        if ($this->read('GET', $this->apiBase().'/v3/domains/'.rawurlencode($domain), notFound: true) === null) {
            throw CampaignsException::providerUnreadable("Mailgun has no domain {$domain} for this key in this region (campaigns.drivers.mailgun.endpoint).");
        }

        $found = [];

        foreach (static::SUPPRESSION_LISTS as $list => $type) {
            $json = $this->read('GET', $this->apiBase().'/v3/'.rawurlencode($domain).'/'.$list.'/'.rawurlencode($email), notFound: true);
            $suppression = $json === null ? null : $this->suppression($json, $type);

            if ($suppression !== null) {
                $found[] = $suppression;
            }
        }

        return $found;
    }

    /**
     * Read through the Metrics API a day at a time. Its start and end are
     * explicit times inside the period, never a duration or the first
     * instant of the next day: Mailgun rounds both down to their day's start
     * and answers every day from the first to the last whole, so an end at
     * midnight would add the next day. The days it answers outside the
     * period are dropped, and a day it leaves out counts 0. Its delivery and
     * failure counts include mail the domain's routes forward, so they're
     * left out; its outgoing count is the domain's own sends.
     */
    public function domainMetrics(string $domain, CarbonInterface $from, CarbonInterface $to): DomainMetrics
    {
        $domain = $this->mailgunDomain($domain);
        $first = Carbon::instance($from)->utc()->startOfDay();
        $last = Carbon::instance($to)->utc()->startOfDay();

        $json = $this->read('POST', $this->apiBase().'/v1/analytics/metrics', [
            'start' => Carbon::instance($from)->utc()->toRfc2822String(),
            'end' => Carbon::instance($to)->utc()->toRfc2822String(),
            'resolution' => 'day',
            'dimensions' => ['time'],
            'metrics' => array_keys(static::METRICS),
            'filter' => ['AND' => [['attribute' => 'domain', 'comparator' => '=', 'values' => [['label' => $domain, 'value' => $domain]]]]],
            'include_aggregates' => false,
        ]);

        $days = [];

        for ($day = $first->copy(); $day->lessThanOrEqualTo($last); $day->addDay()) {
            $days[$day->toDateString()] = array_fill_keys(DomainMetrics::COUNTS, 0);
        }

        foreach (is_array($json['items'] ?? null) ? $json['items'] : [] as $item) {
            $date = $this->metricsDay(is_array($item) ? $item : []);

            if ($date === null || ! isset($days[$date])) {
                continue;
            }

            foreach (static::METRICS as $metric => $count) {
                $value = data_get($item, 'metrics.'.$metric);
                $days[$date][$count] = is_numeric($value) ? max(0, (int) $value) : 0;
            }
        }

        /** @var array<string, array{sent: int, forwarded: int, hard_bounces: int, complaints: int, unsubscribes: int}> $days */
        return new DomainMetrics($days);
    }

    /**
     * The account's processed emails this calendar month (UTC), the count
     * Mailgun bills against the plan: its own sends and the inbound mail its
     * routes forward. Read through the Metrics API account-wide, a day at a
     * time from the month's first instant to now (an end at the next
     * month's first instant would add that month's first day), on both
     * regions' hosts whatever campaigns.drivers.mailgun.endpoint says, and
     * summed; a region that can't be read leaves the other's count with a
     * note. The plan's volume is campaigns.drivers.mailgun.monthly_included,
     * which Mailgun's API doesn't give; Mailgun bills what passes it, so
     * nothing is held back.
     */
    public function usage(): Usage
    {
        $now = now()->utc();
        $from = $now->copy()->startOfMonth();
        $sent = [];
        $failed = [];

        foreach (static::REGIONS as $region => $host) {
            try {
                $json = $this->read('POST', "https://{$host}/v1/analytics/metrics", [
                    'start' => $from->toRfc2822String(),
                    'end' => $now->toRfc2822String(),
                    'resolution' => 'day',
                    'dimensions' => ['time'],
                    'metrics' => ['processed_count'],
                    'include_aggregates' => false,
                ], timeout: static::USAGE_TIMEOUT);
            } catch (CampaignsException $exception) {
                $failed[$region] = $exception->getMessage();

                continue;
            }

            $sent[$region] = 0;

            foreach (is_array($json['items'] ?? null) ? $json['items'] : [] as $item) {
                $date = $this->metricsDay(is_array($item) ? $item : []);
                $value = is_array($item) ? data_get($item, 'metrics.processed_count') : null;

                if ($date !== null && $date >= $from->toDateString() && $date <= $now->toDateString() && is_numeric($value)) {
                    $sent[$region] += max(0, (int) $value);
                }
            }
        }

        if ($sent === []) {
            throw CampaignsException::providerUnreadable((string) reset($failed));
        }

        $notes = [];

        foreach ($failed as $region => $reason) {
            $notes[] = 'This counts the '.implode(' and ', array_keys($sent))." region only: Mailgun's {$region} region couldn't be read. {$reason}";
        }

        $given = config('campaigns.drivers.mailgun.monthly_included');
        $included = filter_var($given, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($included === false) {
            $included = null;
            $notes[] = 'campaigns.drivers.mailgun.monthly_included (CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED) '.($given === null || $given === '' ? 'isn\'t set' : 'isn\'t a whole number above 0, such as 50000').', so the emails the Mailgun plan includes each month aren\'t known and no overage is warned of.'.Docs::see(static::PAGE);
        }

        return new Usage(Usage::MONTH, $from, $now, array_sum($sent), $included, enforced: false, notes: $notes);
    }

    /**
     * The sending domain's webhooks (the Mailgun domain the campaigns mailer
     * sends through, whose logs are read too) on the region's host, read
     * with api_key unless a key is given.
     */
    public function webhooks(string $url, #[SensitiveParameter] ?string $key = null): array
    {
        $reading = $key === null;

        if ($key === null) {
            $configured = config('campaigns.drivers.mailgun.api_key');

            if (! is_string($configured) || ! static::filled('api_key')) {
                throw new CampaignsException('Listing Mailgun\'s webhooks needs an account API key (campaigns.drivers.mailgun.api_key, CAMPAIGNS_MAILGUN_API_KEY); the campaigns mailer\'s sending key can only send. campaigns:webhooks --create asks for a key instead.');
            }

            $key = $configured;
        }

        $held = $this->domainWebhooks($this->webhookDomain(), $this->givenKey($key), $reading);
        $found = [];

        foreach (static::WEBHOOKS as $webhook) {
            $found[$webhook] = $this->posts($held[$webhook] ?? [], $url);
        }

        return $found;
    }

    public function webhookKey(): string
    {
        return 'an account API key with the Admin or Developer role, from API Security in Mailgun\'s dashboard (Support and Analyst keys only read webhooks, and a sending key only sends)';
    }

    /**
     * Lists the domain's webhooks with the key given, then adds $url to each
     * needed one that lacks it: a webhook the listing leaves out is created
     * (POST), and one it lists, even with no addresses, since Mailgun may
     * refuse to create a webhook that exists, gets its addresses back with
     * $url added (PUT, which replaces the whole list, so each goes back as
     * Mailgun gave it). Every
     * webhook's cap is checked before the first write, so a refusal changes
     * nothing; a write that fails names those added before it, which a run
     * again leaves alone.
     */
    public function createWebhooks(string $url, #[SensitiveParameter] string $key): array
    {
        $key = $this->givenKey($key);
        $domain = $this->webhookDomain();
        $held = $this->domainWebhooks($domain, $key, reading: false);
        $missing = [];
        $full = [];

        foreach (static::WEBHOOKS as $webhook) {
            $addresses = $held[$webhook] ?? [];

            if ($this->posts($addresses, $url)) {
                continue;
            }

            if (count($addresses) >= static::WEBHOOK_ADDRESSES) {
                $full[] = $webhook;
            } else {
                // Null for a webhook Mailgun doesn't list, which is created.
                $missing[$webhook] = array_key_exists($webhook, $held) ? $addresses : null;
            }
        }

        if ($full !== []) {
            throw new CampaignsException('Mailgun posts '.implode(', ', $full).' on '.$domain.' to '.static::WEBHOOK_ADDRESSES.' addresses already, the most it takes, so nothing was changed: remove one of each in Mailgun\'s webhooks page, then run it again.');
        }

        $base = $this->apiBase().'/v3/domains/'.rawurlencode($domain).'/webhooks';
        $added = [];

        foreach ($missing as $webhook => $addresses) {
            $fields = array_map(fn (string $address): array => ['name' => 'url', 'contents' => $address], [...$addresses ?? [], $url]);

            try {
                if ($addresses === null) {
                    $this->webhooksRequest('POST', $base, $key, false, $domain, [['name' => 'id', 'contents' => $webhook], ...$fields]);
                } else {
                    $this->webhooksRequest('PUT', $base.'/'.rawurlencode($webhook), $key, false, $domain, $fields);
                }
            } catch (CampaignsException $exception) {
                throw $added === [] ? $exception : new CampaignsException($exception->getMessage().' '.implode(', ', $added).' had the address added before it; running it again adds the rest.');
            }

            $added[] = $webhook;
        }

        return $added;
    }

    /**
     * The Logs API's events matching a filter in a period, oldest first, a
     * page of 100 at a time, following its page token to the end or the
     * page limit. The period starts no earlier than the logs reach. Events
     * the package doesn't act on are left out. The generator returns true
     * when it stopped at the page limit with pages left.
     *
     * @param  list<array<string, mixed>>  $filter
     *
     * @template TItem of object
     *
     * @param  ?list<string>  $types  the event types asked for; null for every one the package reads
     * @param  ?Closure(array<mixed>): ?TItem  $map  what each item is read as; null for a Feedback
     * @return Generator<int, ($map is null ? Feedback : TItem), mixed, bool>
     */
    protected function logs(array $filter, CarbonInterface $from, CarbonInterface $to, int $pages = PHP_INT_MAX, ?array $types = null, ?Closure $map = null): Generator
    {
        $map ??= fn (array $item): ?Feedback => $this->feedback($item, null);

        // A minute inside the retention, so a start at its edge is never
        // refused as too old.
        $oldest = now()->subDays($this->logDays())->addMinute();
        $from = $from->lessThan($oldest) ? $oldest : $from;

        if ($from->greaterThanOrEqualTo($to)) {
            return false;
        }

        $token = null;
        $seen = [];

        for ($page = 0; $page < $pages; $page++) {
            $json = $this->read('POST', $this->apiBase().'/v1/analytics/logs', [
                'start' => Carbon::instance($from)->utc()->toRfc2822String(),
                'end' => Carbon::instance($to)->utc()->toRfc2822String(),
                'events' => $types ?? array_keys(static::EVENT_TYPES),
                'filter' => ['AND' => $filter],
                'pagination' => array_filter([
                    'sort' => 'timestamp:asc',
                    'limit' => 100,
                    'token' => $token,
                ]),
            ]);

            $items = is_array($json['items'] ?? null) ? $json['items'] : [];

            foreach ($items as $item) {
                $read = is_array($item) ? $map($item) : null;

                if ($read !== null) {
                    yield $read;
                }
            }

            $token = data_get($json, 'pagination.next');

            if ($items === [] || ! is_string($token) || $token === '' || isset($seen[$token])) {
                return false;
            }

            $seen[$token] = true;
        }

        return true;
    }

    /**
     * A metrics item's UTC date, from its time dimension (the day's start as
     * an RFC 2822 time).
     *
     * @param  array<mixed>  $item
     */
    protected function metricsDay(array $item): ?string
    {
        foreach (is_array($item['dimensions'] ?? null) ? $item['dimensions'] : [] as $dimension) {
            // A blank would parse as now.
            if (is_array($dimension) && ($dimension['dimension'] ?? null) === 'time' && is_string($dimension['value'] ?? null) && trim($dimension['value']) !== '') {
                try {
                    return Carbon::parse($dimension['value'])->utc()->toDateString();
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * The domain Mailgun knows the marketing domain's mail by: the campaigns
     * mailer's own Mailgun domain when it names one (a From address on
     * example.com can send through mg.example.com), since Mailgun keeps logs
     * and suppressions by the domain it sent through. Any other domain is
     * asked for as given.
     */
    protected function mailgunDomain(string $domain): string
    {
        try {
            $marketing = Sender::domain();
        } catch (CampaignsException) {
            return $domain;
        }

        $sendsThrough = $this->mailerSetting('domain');

        return strtolower($domain) === $marketing && is_string($sendsThrough) && trim($sendsThrough) !== ''
            ? strtolower(trim($sendsThrough))
            : $domain;
    }

    /**
     * One request to Mailgun's API with the reading key, its JSON answer, or
     * null for a 404 where one means "not there". Nothing that fails here is
     * chained or quotes the request: its address can hold a recipient's, and
     * Mailgun's answer can name one.
     *
     * @param  array<string, mixed>  $body
     * @return ?array<mixed>
     *
     * @throws CampaignsException
     */
    protected function read(string $method, string $url, array $body = [], bool $notFound = false, int $timeout = 30): ?array
    {
        $key = config('campaigns.drivers.mailgun.api_key');

        if (! is_string($key) || ! static::filled('api_key')) {
            throw new CampaignsException('Reading Mailgun\'s logs, suppressions, metrics and usage needs an API key that can read them (campaigns.drivers.mailgun.api_key, CAMPAIGNS_MAILGUN_API_KEY); the campaigns mailer\'s sending key can only send.');
        }

        $request = Http::withBasicAuth('api', $key)->acceptJson()->connectTimeout(min(10, $timeout))->timeout($timeout);

        try {
            $response = $method === 'POST' ? $request->post($url, $body) : $request->get($url);
        } catch (Throwable $exception) {
            throw CampaignsException::providerUnreadable('Mailgun couldn\'t be reached ('.class_basename($exception).').');
        }

        if ($notFound && $response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            $fix = match ($response->status()) {
                401, 403 => ' campaigns.drivers.mailgun.api_key must be an account API key that may read logs, metrics and suppressions (a domain sending key can only send), in the region campaigns.drivers.mailgun.endpoint names.',
                404 => ' Check that the sending domain exists in the region campaigns.drivers.mailgun.endpoint names.',
                default => '',
            };

            throw CampaignsException::providerUnreadable("Mailgun answered {$response->status()} when its logs, suppressions or metrics were read.{$fix}");
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw CampaignsException::providerUnreadable('Mailgun\'s answer couldn\'t be read.');
        }

        return $json;
    }

    /**
     * The domain whose webhooks are read and added: the marketing domain as
     * Mailgun knows its mail (mailgunDomain()).
     *
     * @throws CampaignsException when no sending domain is configured
     */
    protected function webhookDomain(): string
    {
        return $this->mailgunDomain(Sender::domain());
    }

    /**
     * A key as given, trimmed, refused when blank before anything is sent.
     *
     * @throws CampaignsException
     */
    protected function givenKey(#[SensitiveParameter] string $key): string
    {
        $key = trim($key);

        if ($key === '') {
            throw new CampaignsException('No Mailgun API key was given, so nothing was asked of Mailgun.');
        }

        return $key;
    }

    /**
     * Whether a webhook's addresses hold $url (WebhookAddress::same()).
     *
     * @param  list<string>  $addresses
     */
    protected function posts(array $addresses, string $url): bool
    {
        foreach ($addresses as $address) {
            if (WebhookAddress::same($address, $url)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The domain's webhooks the package needs, each with the addresses
     * Mailgun posts it to; one the listing leaves out is left out, and one
     * it lists with no addresses is kept with none. Read
     * strictly, since adding to a webhook replaces its whole list: an answer
     * without its webhooks map, or a needed webhook whose addresses aren't a
     * list of text, is unreadable, never "none".
     *
     * @return array<string, list<string>>
     *
     * @throws CampaignsException
     */
    protected function domainWebhooks(string $domain, #[SensitiveParameter] string $key, bool $reading): array
    {
        $json = $this->webhooksRequest('GET', $this->apiBase().'/v3/domains/'.rawurlencode($domain).'/webhooks', $key, $reading, $domain);
        $webhooks = $json['webhooks'] ?? null;

        if (! is_array($webhooks) || ($webhooks !== [] && array_is_list($webhooks))) {
            throw CampaignsException::providerUnreadable('Mailgun\'s list of the domain\'s webhooks couldn\'t be read.');
        }

        $held = [];

        foreach (static::WEBHOOKS as $webhook) {
            if (! array_key_exists($webhook, $webhooks)) {
                continue;
            }

            $addresses = is_array($webhooks[$webhook]) ? ($webhooks[$webhook]['urls'] ?? null) : null;

            if (! is_array($addresses) || ! array_is_list($addresses) || array_filter($addresses, fn (mixed $address): bool => ! is_string($address)) !== []) {
                throw CampaignsException::providerUnreadable("Mailgun's addresses for the {$webhook} webhook couldn't be read.");
            }

            /** @var list<string> $addresses */
            $held[$webhook] = $addresses;
        }

        return $held;
    }

    /**
     * One request to Mailgun's Webhooks API, its JSON answer (empty for a
     * write's answer that isn't JSON, which the write doesn't read). A
     * refused key is named by what it was: api_key while $reading, else the
     * role a key needs to add webhooks. Nothing that fails is chained or
     * quotes Mailgun's answer, and nothing names the key.
     *
     * @param  list<array{name: string, contents: string}>  $fields  multipart fields, a name repeated for a list
     * @return array<mixed>
     *
     * @throws CampaignsException
     */
    protected function webhooksRequest(string $method, string $url, #[SensitiveParameter] string $key, bool $reading, string $domain, array $fields = []): array
    {
        $request = Http::withBasicAuth('api', $key)->acceptJson()->connectTimeout(10)->timeout(30);
        $doing = $method === 'GET' ? 'the domain\'s webhooks were read' : 'a webhook was added';

        try {
            $response = match ($method) {
                'POST' => $request->asMultipart()->post($url, $fields),
                'PUT' => $request->asMultipart()->put($url, $fields),
                default => $request->get($url),
            };
        } catch (Throwable $exception) {
            throw CampaignsException::providerUnreadable('Mailgun couldn\'t be reached ('.class_basename($exception).').');
        }

        if (! $response->successful()) {
            $fix = match ($response->status()) {
                401, 403 => $reading
                    ? ' campaigns.drivers.mailgun.api_key (CAMPAIGNS_MAILGUN_API_KEY) must be an account API key, which any role may use to read webhooks (a sending key can only send), in the region campaigns.drivers.mailgun.endpoint names.'
                    : ' The key must be an account API key with the Admin or Developer role (Support and Analyst keys only read webhooks, and a sending key only sends), in the region campaigns.drivers.mailgun.endpoint names.',
                404 => " Check that the domain {$domain} exists in the region campaigns.drivers.mailgun.endpoint names.",
                default => '',
            };

            throw CampaignsException::providerUnreadable("Mailgun answered {$response->status()} when {$doing}.{$fix}");
        }

        // Decoded here rather than by json(), whose flags an app may set to
        // throw: a write's answer that isn't JSON still means it was taken.
        $json = json_decode($response->body(), true);

        if (is_array($json)) {
            return $json;
        }

        if ($method === 'GET') {
            throw CampaignsException::providerUnreadable('Mailgun\'s answer couldn\'t be read.');
        }

        return [];
    }

    /**
     * Whether a key of the driver's block holds something: a blank env line
     * arrives as '', and spaces are no key either.
     */
    protected static function filled(string $key): bool
    {
        $value = config("campaigns.drivers.mailgun.{$key}");

        return is_string($value) && trim($value) !== '';
    }

    /**
     * The API's address for the region: campaigns.drivers.mailgun.endpoint,
     * else the campaigns mailer's endpoint (or services.mailgun's, which
     * Laravel uses for a mailer with no secret of its own), else Mailgun's US
     * host.
     */
    public function apiBase(): string
    {
        $endpoint = config('campaigns.drivers.mailgun.endpoint');

        if (! is_string($endpoint) || trim($endpoint) === '') {
            $endpoint = $this->mailerSetting('endpoint');
        }

        return 'https://'.(static::host($endpoint) ?? 'api.mailgun.net');
    }

    /**
     * One of the campaigns mailer's Mailgun settings, or services.mailgun's,
     * which Laravel uses for a mailer with no secret key of its own. A
     * mailer whose secret is there but empty means its own settings, though
     * Laravel would swap them for services.mailgun's, and mailer() refuses
     * to send through it, so nothing is read for the other domain either.
     */
    protected function mailerSetting(string $key): mixed
    {
        $mailer = config('mail.mailers.'.trim(Sender::mailer()));

        return is_array($mailer) && array_key_exists('secret', $mailer) ? ($mailer[$key] ?? null) : config('services.mailgun.'.$key);
    }

    /**
     * A suppression list's next page, which Mailgun gives as a whole address:
     * followed only on the same host, so the key never goes anywhere else.
     */
    protected function nextPage(mixed $url): string
    {
        $base = $this->apiBase().'/';

        if (! is_string($url) || ! str_starts_with($url, $base)) {
            throw CampaignsException::providerUnreadable('Mailgun\'s suppression list pointed its next page away from its API.');
        }

        return $url;
    }

    /**
     * One record of a suppression list. Its error text is scrubbed of
     * addresses, since a mail server's refusal often quotes one.
     *
     * @param  array<mixed>  $item
     */
    protected function suppression(array $item, SuppressionType $type): ?Suppression
    {
        $email = $this->string($item['address'] ?? null);
        $tags = $item['tags'] ?? null;

        // An unsubscribe from some tags only ('*' is every tag) stops only
        // mail carrying them, and a campaign's tag is its own key.
        if ($email === null || ($type === SuppressionType::Unsubscribe && is_array($tags) && $tags !== [] && ! in_array('*', $tags, true))) {
            return null;
        }

        try {
            $since = is_string($item['created_at'] ?? null) && trim($item['created_at']) !== '' ? Carbon::parse($item['created_at']) : null;
        } catch (Throwable) {
            $since = null;
        }

        $reason = trim(implode(' ', array_filter([
            is_scalar($item['code'] ?? null) ? (string) $item['code'] : null,
            is_string($item['error'] ?? null) ? $item['error'] : null,
        ])));

        return new Suppression($email, $type, $since, $reason === '' ? null : SendFailed::scrub($reason, 255));
    }

    /**
     * The campaigns mailer, checked before anything is sent: a mailer that
     * isn't named or can't be built, one that would put Mailgun's options in
     * the email, or one that delivers nothing in production refuses for the
     * whole domain until its config is fixed.
     *
     * @throws SendFailed
     */
    protected function mailer(): MailerContract
    {
        $name = trim(Sender::mailer());
        $config = config('mail.mailers.'.$name);

        // Laravel swaps a mailgun mailer's whole config for services.mailgun
        // when its secret is null, so an unset env value would send the
        // campaigns through that domain and key, usually the transactional
        // ones; a blank one would only meet Mailgun's 401. A mailer with no
        // secret key at all shares services.mailgun on purpose.
        $ownSettings = is_array($config) && array_key_exists('secret', $config)
            && strtolower(trim(is_string($config['transport'] ?? null) ? $config['transport'] : '')) === 'mailgun';

        if ($ownSettings && (! is_string($config['secret']) || trim($config['secret']) === '')) {
            throw new SendFailed(SendFailure::DomainRefused, "The campaigns mailer \"{$name}\" has an empty secret: set CAMPAIGNS_MAILGUN_SECRET (campaigns.drivers.mailgun.secret), or in a mailer of your own set its secret or remove the key to send with services.mailgun's settings.");
        }

        // Laravel hands the domain to Symfony as the DSN's password, so a
        // blank one fails to build with Symfony's words; name the setting.
        if ($ownSettings && (! is_string($config['domain'] ?? null) || trim($config['domain']) === '')) {
            throw new SendFailed(SendFailure::DomainRefused, "The campaigns mailer \"{$name}\" has no domain: set CAMPAIGNS_MAILGUN_DOMAIN (campaigns.drivers.mailgun.domain), CAMPAIGNS_DOMAIN or CAMPAIGNS_FROM_ADDRESS, or the domain of a mailer of your own.");
        }

        return $this->campaignsMailer(MailgunApiTransport::class, 'Mailgun\'s API', "the mailgun transport with 'scheme' => 'api'");
    }

    protected function failure(HttpTransportException $exception): SendFailed
    {
        if ($exception->getPrevious() instanceof HttpClientTransportException) {
            return new SendFailed(SendFailure::Unclear, 'The connection to Mailgun failed before it answered, so it may have the message.');
        }

        try {
            $status = $exception->getResponse()->getStatusCode();
        } catch (Throwable) {
            return new SendFailed(SendFailure::Unclear, 'Mailgun\'s answer couldn\'t be read, so it may have the message.');
        }

        $failure = match (true) {
            in_array($status, static::NOT_ACCEPTED, true) => SendFailure::NotAccepted,
            in_array($status, static::DOMAIN_REFUSED, true) => SendFailure::DomainRefused,
            default => SendFailure::Unclear,
        };

        $reason = $this->reason($exception);

        return new SendFailed($failure, "Mailgun answered {$status}".($reason === '' ? '.' : ": {$reason}"), $status);
    }

    /**
     * Mailgun's own words for a refusal, without any address in them.
     */
    protected function reason(HttpTransportException $exception): string
    {
        try {
            $body = $exception->getResponse()->getContent(false);
        } catch (Throwable) {
            return '';
        }

        $json = json_decode($body, true);

        $text = match (true) {
            is_array($json) && is_string($json['message'] ?? null) => $json['message'],
            is_string($json) => $json,
            default => strip_tags($body),
        };

        return SendFailed::scrub($text);
    }

    /**
     * One Mailgun event in the package's terms, or null for an event the
     * package doesn't act on or one too broken to place. The details kept
     * are those an effect or a report reads; the recipient's address, IP,
     * the message's headers and the envelope stay out, and the delivery
     * status's text is scrubbed of addresses, since a mail server's refusal
     * often quotes one. user-variables is an object when the message carried
     * any and an empty array when it didn't.
     *
     * @param  array<mixed>  $event
     */
    protected function feedback(array $event, ?string $replayKey): ?Feedback
    {
        $name = $event['event'] ?? null;
        $type = is_string($name) ? (static::EVENT_TYPES[$name] ?? null) : null;
        $id = $event['id'] ?? null;
        $occurredAt = $this->time($event['timestamp'] ?? null, $event['@timestamp'] ?? null);

        if ($type === null || ! is_string($id) || $id === '' || strlen($id) > 255 || $occurredAt === null) {
            return null;
        }

        $variables = $event['user-variables'] ?? [];

        if (is_string($variables)) {
            $variables = json_decode($variables, true);
        }

        $variables = is_array($variables) ? $variables : [];
        $status = is_array($event['delivery-status'] ?? null) ? $event['delivery-status'] : [];
        $flags = is_array($event['flags'] ?? null) ? $event['flags'] : [];

        // Without the angle brackets, as the package stores the id it got
        // when Mailgun took the message.
        $messageId = $this->string(trim((string) $this->string(data_get($event, 'message.headers.message-id')), '<>'));
        $severity = $this->string($event['severity'] ?? null);
        $reason = $this->string($event['reason'] ?? null);
        $code = is_numeric($status['code'] ?? null) ? (int) $status['code'] : null;
        $bounceType = $this->string($status['bounce-type'] ?? null);
        $failure = $type === FeedbackType::Failed ? $this->deliveryFailure($severity, $reason, $code, $bounceType) : null;
        $enhanced = $this->string($status['enhanced-code'] ?? null, 16);

        return new Feedback(
            providerEventId: $id,
            type: $type,
            occurredAt: $occurredAt,
            messageUuid: $this->string($variables[OutgoingMessage::MESSAGE_KEY] ?? null),
            testSendUuid: $this->string($variables[OutgoingMessage::TEST_KEY] ?? null),
            providerMessageId: $messageId,
            severity: $severity,
            reason: $reason,
            failure: $failure,
            code: $code,
            replayKey: $replayKey,
            payload: array_filter([
                'delivery-status' => array_filter([
                    'attempt-no' => is_int($status['attempt-no'] ?? null) ? $status['attempt-no'] : null,
                    'bounce-type' => $bounceType,
                    'enhanced-code' => $this->string($status['enhanced-code'] ?? null),
                    'message' => is_string($status['message'] ?? null) ? SendFailed::scrub($status['message'], 255) : null,
                ], fn (mixed $value): bool => $value !== null && $value !== ''),
                'recipient-provider' => $this->string($event['recipient-provider'] ?? null),
                'is-test-mode' => is_bool($flags['is-test-mode'] ?? null) ? $flags['is-test-mode'] : null,
                'is-routed' => is_bool($flags['is-routed'] ?? null) ? $flags['is-routed'] : null,
            ], fn (mixed $value): bool => $value !== null && $value !== []),
            enhancedStatus: $failure === null ? null : $enhanced,
            noMail: $failure?->isFinal() === true && static::saysNoMail($code, $enhanced),
        );
    }

    /**
     * A Logs API item of the app's other mail as a delivery or a failure:
     * null for any other event and one without a recipient or time; ignored
     * for one sent in test mode and the package's own campaign and test
     * emails, which their own events settle (a domain may send both).
     *
     * @param  array<mixed>  $item
     */
    protected function delivery(array $item): ?Delivery
    {
        $name = $item['event'] ?? null;
        $recipient = $this->string($item['recipient'] ?? null, 512);
        $occurredAt = $this->time($item['timestamp'] ?? null, $item['@timestamp'] ?? null);
        $flags = is_array($item['flags'] ?? null) ? $item['flags'] : [];

        $variables = $item['user-variables'] ?? [];
        $variables = is_string($variables) ? json_decode($variables, true) : $variables;
        $ours = is_array($variables) && (isset($variables[OutgoingMessage::MESSAGE_KEY]) || isset($variables[OutgoingMessage::TEST_KEY]));

        if (! in_array($name, ['delivered', 'failed'], true) || $recipient === null || $occurredAt === null) {
            return null;
        }

        if (($flags['is-test-mode'] ?? false) === true || $ours) {
            return new Delivery($recipient, $name === 'delivered', $occurredAt, ignored: true);
        }

        if ($name === 'delivered') {
            return new Delivery($recipient, true, $occurredAt);
        }

        $status = is_array($item['delivery-status'] ?? null) ? $item['delivery-status'] : [];
        $code = is_numeric($status['code'] ?? null) ? (int) $status['code'] : null;
        $failure = $this->deliveryFailure($this->string($item['severity'] ?? null), $this->string($item['reason'] ?? null), $code, $this->string($status['bounce-type'] ?? null));
        $enhanced = $this->string($status['enhanced-code'] ?? null, 16);

        return new Delivery(
            recipient: $recipient,
            delivered: false,
            occurredAt: $occurredAt,
            final: $failure->isFinal(),
            failure: $failure,
            code: $code,
            enhancedStatus: $enhanced,
            noMail: $failure->isFinal() && static::saysNoMail($code, $enhanced),
        );
    }

    /**
     * Whether a failure's code says the recipient's domain takes no mail.
     */
    protected static function saysNoMail(?int $code, ?string $enhanced): bool
    {
        return $code === static::NO_MX || in_array($enhanced, Feedback::NO_MAIL_STATUSES, true);
    }

    /**
     * What a failed event means. Mailgun's suppressions come first: it sent
     * nothing, since it holds the address on one of its lists. A block of the
     * sender and code 611 say nothing about the address, still being tried or
     * not. Anything else that isn't permanent is still being tried (a
     * temporary failure, and Mailgun's internal codes, whose severity it
     * doesn't document), so it counts for nothing yet: Mailgun reports a
     * permanent "old" once it gives up. Of the permanent ones, 612 and a soft
     * bounce type count one soft bounce, a hard bounce type is a hard bounce,
     * and only then does the reason decide: "bounce" hard, "old" (given up
     * after retries) soft. Mailgun suppresses only hard ones, so a bounce
     * whose type is soft never blocks the address for good.
     */
    protected function deliveryFailure(?string $severity, ?string $reason, ?int $code, ?string $bounceType): DeliveryFailure
    {
        $permanent = $severity === 'permanent';

        return match (true) {
            $reason === 'suppress-bounce' => DeliveryFailure::SuppressedBounce,
            $reason === 'suppress-complaint' => DeliveryFailure::SuppressedComplaint,
            $reason === 'suppress-unsubscribe' => DeliveryFailure::SuppressedUnsubscribe,
            $reason === 'espblock', in_array($code, static::NOT_THE_ADDRESS, true) => $permanent ? DeliveryFailure::SenderBlocked : DeliveryFailure::SenderDeferred,
            ! $permanent => DeliveryFailure::Deferred,
            $code === static::UNREACHABLE, $bounceType === 'soft' => DeliveryFailure::SoftBounce,
            $bounceType === 'hard' => DeliveryFailure::HardBounce,
            $reason === 'bounce' => DeliveryFailure::HardBounce,
            $reason === 'old' => DeliveryFailure::SoftBounce,
            default => DeliveryFailure::Other,
        };
    }

    /**
     * A non-empty string from an event's field, cut to fit, or null.
     */
    protected function string(mixed $value, int $max = 255): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_strimwidth(trim($value), 0, $max);
    }

    /**
     * An event's time: a webhook's event-data has a Unix "timestamp", a
     * Logs API item an ISO "@timestamp".
     */
    protected function time(mixed $timestamp, mixed $iso): ?Carbon
    {
        // A number Carbon can't place (1e30) is no time, never a 500 that
        // Mailgun retries for hours.
        if (is_numeric($timestamp)) {
            try {
                return Carbon::createFromTimestampUTC((float) $timestamp);
            } catch (Throwable) {
                return null;
            }
        }

        if (! is_string($iso) || trim($iso) === '') {
            return null;
        }

        try {
            return Carbon::parse($iso)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
