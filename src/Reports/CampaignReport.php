<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\FreezeCampaignAction;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\Actions\UnsubscribeAction;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\TrackedLinks;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\RevisionContent;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\Stubs;

/**
 * A campaign's numbers, in counts only (no address ever appears): its
 * messages by status; its sends (the emails the provider took), deliveries,
 * failures by kind, hard bounces, spam reports and unsubscribes (split by
 * how: a mail app's one-click, the page, the provider's own link); the
 * people who opened and clicked, with every human and machine open and click
 * the package's own pixel and links recorded, and per link the email tracks
 * the people who clicked it as well as its raw clicks, a link nobody
 * clicked included, then the people behind each label its links carry; the
 * rates, spam reports and unsubscribes per send as the stop-loss measures
 * them, opens and clicks per delivery, machines left out; the same numbers
 * by list, language, engagement tier (as it stood at the start) and mailbox
 * provider; the hard bounces each group of addresses was expected to bring
 * beside those it did; a timeline by day in the app's timezone; and the
 * queue as it stands now.
 *
 * An email sent through a driver that reads nothing back (no webhooks, no
 * logs) never shows as delivered: it ends at sent. Its opens and clicks are
 * counted per sent email instead, the delivery rate leaves it out (null when
 * every email went that way), and the rates' basis says which (sent, or
 * delivered_or_sent after a switch between the two kinds mid-campaign). A
 * driver no longer configured, or one that can't be built, counts as one
 * that reads nothing back, since nothing more arrives through it.
 *
 * It is worked out from the messages and the provider's events each time it
 * is read, since a campaign's numbers keep moving after it completes (late
 * bounces, opens, the reconciler), until FreezeReportAction keeps it on the
 * campaign, before the events it counts are pruned. The queue is always now.
 */
class CampaignReport
{
    /**
     * The most links listed, those the most people clicked first, and the
     * most labels.
     */
    public const LINKS = 100;

    /**
     * Messages and events read at a time.
     */
    public const CHUNK = 1000;

    /**
     * The most different values a breakdown by custom field counts, all held
     * at once: a field with more names people (an id, a date), not groups.
     */
    public const FIELD_VALUES = 10000;

    /**
     * Where a message's address is gone with its person.
     */
    public const UNKNOWN_PROVIDER = 'unknown';

    /**
     * A breakdown's row: how many of its messages did each thing.
     */
    protected const ROW = [
        'messages' => 0,
        'sends' => 0,
        'delivered' => 0,
        'hard_bounces' => 0,
        'sender_blocked' => 0,
        'complaints' => 0,
        'unsubscribes' => 0,
        'opened' => 0,
        'clicked' => 0,
    ];

    /**
     * What happened on a day, by when each message's step happened.
     */
    protected const DAY = [
        'sent' => 0,
        'delivered' => 0,
        'failed' => 0,
        'hard_bounces' => 0,
        'opened' => 0,
        'clicked' => 0,
        'complaints' => 0,
        'unsubscribes' => 0,
    ];

    /**
     * The report an agent reads: the frozen one when there is one, else
     * worked out now; whether it tracked opens and clicks, its pauses and its
     * queue always now.
     *
     * @return array<string, mixed>
     */
    public static function for(Campaign $campaign): array
    {
        $report = $campaign->report ?? static::build($campaign);
        $about = is_array($report['campaign'] ?? null) ? $report['campaign'] : [];
        $statuses = is_array($report['statuses'] ?? null) ? $report['statuses'] : [];

        return [
            ...$report,
            // A report kept before a status was added names it too.
            'statuses' => [...array_fill_keys(array_column(MessageStatus::cases(), 'value'), 0), ...$statuses],
            // Read now, so a report kept before they were counted shows them
            // too: neither changes once the campaign is done.
            'campaign' => [...$about, 'track_opens' => $campaign->track_opens, 'track_clicks' => $campaign->track_clicks],
            'pauses' => PauseHistory::counts($campaign),
            'queue' => static::queue($campaign),
        ];
    }

    /**
     * The report worked out now, without the queue.
     *
     * @return array<string, mixed>
     */
    public static function build(Campaign $campaign): array
    {
        $statuses = array_fill_keys(array_column(MessageStatus::cases(), 'value'), 0);
        $totals = [...static::ROW, 'unsent' => 0];
        $failures = [];
        $byList = [];
        $byLocale = [];
        $byTier = array_fill_keys(array_column(EngagementTier::cases(), 'value'), static::ROW);
        $byProvider = array_fill_keys([...array_column(MailboxProvider::cases(), 'value'), static::UNKNOWN_PROVIDER], static::ROW);
        $timeline = [];
        $unsubscribed = [];
        $lists = CampaignList::query()->pluck('key', 'id');
        $tiers = EngagementTier::cases();
        $days = static::days();
        $drivers = app(DriverManager::class);
        $readsBack = [];
        // Sends through a driver that reads back, and the emails that
        // reached someone as far as the package can tell: delivered, or sent
        // through one that doesn't.
        $confirmable = $unconfirmable = $reached = 0;
        $byGroup = [];
        $estimated = Stubs::ran('1.1', $campaign->getConnection()) ? ['reads_back', 'risk_group', 'bounce_risk'] : [];
        // From 1.2 an email keeps its tier, which the verified order's
        // positions no longer carry.
        $tierColumn = Stubs::ran('1.2', $campaign->getConnection()) ? ['tier'] : [];

        // Plain rows, not models: hydrating each message and its dates
        // outlasts a request's time limit once a campaign reaches hundreds
        // of thousands.
        $messages = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->toBase()
            ->select(['id', 'uuid', 'list_ids', 'email', 'locale', 'position', 'status', 'driver', 'sent_at', 'delivered_at', 'opened_at', 'clicked_at', 'unsubscribed_at', 'complained_at', 'failed_at', 'failure_reason', ...$estimated, ...$tierColumn])
            ->lazyById(static::CHUNK, 'id');

        foreach ($messages as $message) {
            $status = (string) $message->status;
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            $row = static::row($message);

            static::add($totals, $row);
            $totals['unsent'] += (int) in_array($status, [MessageStatus::Pending->value, MessageStatus::Queued->value], true);

            if ($message->sent_at !== null) {
                // A delivered email's driver read back, whatever it is now;
                // the send's claim writes the driver, and an email without one
                // is read as one whose delivery would be reported.
                $delivered = $status === MessageStatus::Delivered->value;
                $driver = $message->driver;
                $confirmed = $delivered || $driver === null || ($readsBack[$driver] ??= $drivers->readsBack($driver));

                if ($confirmed) {
                    $confirmable++;
                    $reached += (int) $delivered;
                } else {
                    $unconfirmable++;
                    $reached += (int) ($status === MessageStatus::Sent->value);
                }
            }

            if ($status === MessageStatus::Failed->value) {
                $reason = $message->failure_reason ?? DeliveryFailure::Other->value;
                $failures[$reason] = ($failures[$reason] ?? 0) + 1;
            }

            foreach (static::listIds($message->list_ids) as $listId) {
                $key = (string) ($lists[$listId] ?? "#{$listId}");
                $byList[$key] ??= static::ROW;
                static::add($byList[$key], $row);
            }

            $locale = $message->locale ?? 'none';
            $byLocale[$locale] ??= static::ROW;
            static::add($byLocale[$locale], $row);

            $tier = EngagementTier::tryFrom((string) ($message->tier ?? ''))->value
                ?? ($tiers[intdiv((int) $message->position, FreezeCampaignAction::TIER_STEP)] ?? EngagementTier::Silent)->value;
            static::add($byTier[$tier], $row);

            $provider = $message->email === null ? static::UNKNOWN_PROVIDER : MailboxProvider::fromEmail((string) $message->email)->value;
            static::add($byProvider[$provider], $row);

            // Only an email whose driver would hear of its bounce: one that
            // reads nothing back would show none, whatever came of them.
            if ($estimated !== [] && $message->risk_group !== null) {
                $byGroup[$message->risk_group] ??= ['sends' => 0, 'expected' => 0, 'hard_bounces' => 0, 'told' => $message->bounce_risk !== null];

                if ($message->sent_at !== null && (bool) $message->reads_back) {
                    $byGroup[$message->risk_group]['sends']++;
                    $byGroup[$message->risk_group]['expected'] += (int) $message->bounce_risk;
                    $byGroup[$message->risk_group]['hard_bounces'] += $row['hard_bounces'];
                }
            }

            $timeline = static::timeline($timeline, $message, $row, $days);

            if ($message->unsubscribed_at !== null) {
                $unsubscribed[] = (string) $message->uuid;
            }
        }

        ksort($failures);
        ksort($byList);
        ksort($byLocale);
        ksort($timeline);

        [$opens, $clicks, $links, $linksTotal, $labels, $labelsTotal] = static::events($campaign);

        return [
            'campaign' => [
                'key' => $campaign->key,
                'name' => $campaign->name,
                'status' => $campaign->status->value,
                'recipients' => $campaign->recipient_count,
                'started_at' => $campaign->started_at?->toIso8601String(),
                'completed_at' => $campaign->completed_at?->toIso8601String(),
                'canceled_at' => $campaign->canceled_at?->toIso8601String(),
            ],
            'messages' => $totals['messages'],
            'statuses' => $statuses,
            'sends' => $totals['sends'],
            'unsent' => $totals['unsent'],
            'delivered' => $totals['delivered'],
            'failures' => $failures,
            'hard_bounces' => $totals['hard_bounces'],
            'complaints' => $totals['complaints'],
            'unsubscribes' => ['total' => $totals['unsubscribes'], ...static::unsubscribes($unsubscribed)],
            'opens' => ['people' => $totals['opened'], ...$opens],
            'clicks' => ['people' => $totals['clicked'], ...$clicks],
            'rates' => [
                'delivery' => static::rate($totals['delivered'], $confirmable),
                'hard_bounce' => static::rate($totals['hard_bounces'], $totals['sends']),
                'complaint' => static::rate($totals['complaints'], $totals['sends']),
                'unsubscribe' => static::rate($totals['unsubscribes'], $totals['sends']),
                'open' => static::rate($totals['opened'], $reached),
                'click' => static::rate($totals['clicked'], $reached),
                'basis' => match (true) {
                    $unconfirmable === 0 => 'delivered',
                    $confirmable === 0 => 'sent',
                    default => 'delivered_or_sent',
                },
            ],
            'links' => $links,
            'links_total' => $linksTotal,
            'labels' => $labels,
            'labels_total' => $labelsTotal,
            'by_list' => $byList,
            'by_locale' => $byLocale,
            'by_tier' => $byTier,
            'by_provider' => $byProvider,
            'bounces_by_group' => $byGroup === [] ? null : static::bouncesByGroup($byGroup),
            'timeline' => $timeline,
            'computed_at' => now()->toIso8601String(),
            'frozen_at' => null,
        ];
    }

    /**
     * Each group the freeze put recipients in (Addresses\Risk), the one
     * sent the most first: how many hard bounces its emails were expected to
     * bring, null where nobody could say, beside those they did.
     *
     * @param  non-empty-array<array-key, array{sends: int, expected: int, hard_bounces: int, told: bool}>  $groups
     * @return list<array{provider: ?string, verdict: string, reason: ?string, sends: int, expected_hard_bounces: ?float, hard_bounces: int}>
     */
    protected static function bouncesByGroup(array $groups): array
    {
        $rows = [];

        foreach ($groups as $name => $group) {
            $rows[] = [
                ...Risk::named((string) $name),
                'sends' => $group['sends'],
                'expected_hard_bounces' => $group['told'] ? round($group['expected'] / 10_000, 1) : null,
                'hard_bounces' => $group['hard_bounces'],
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$b['sends'], $a['verdict'], $a['provider'], $a['reason']] <=> [$a['sends'], $b['verdict'], $b['provider'], $b['reason']]);

        return $rows;
    }

    /**
     * The campaign's messages by what their people hold in one custom field:
     * each value a row of its own, as it is stored (the text "1" isn't the
     * number 1), then the people without the field (or with null in it) and
     * the messages whose person has left, so the rows add up to the
     * campaign's messages.
     *
     * Worked out from the messages each time, never kept with the report:
     * messages outlast the events a report is frozen for, so it reads the
     * same for a running campaign, a finished one and one with its report
     * frozen. The values are the people's now, not as they stood at the
     * start.
     *
     * @return array{field: string, values: list<array<string, mixed>>, without: array<string, int>, gone: array<string, int>}
     *
     * @throws CampaignsException for a name no custom field can have, or a field with more than FIELD_VALUES values
     */
    public static function byCustomField(Campaign $campaign, string $field): array
    {
        if (preg_match(SubscriberFilters::CUSTOM_FIELD_NAME, $field) !== 1) {
            throw CampaignsException::invalidValue('custom field names', 'are letters, digits and underscores, starting with a letter or an underscore');
        }

        $values = [];
        $without = $gone = static::ROW;

        $messages = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->toBase()
            ->leftJoin('campaign_subscribers', 'campaign_subscribers.id', '=', 'campaign_messages.subscriber_id')
            ->select([
                'campaign_messages.id', 'campaign_messages.status', 'campaign_messages.sent_at', 'campaign_messages.opened_at', 'campaign_messages.clicked_at',
                'campaign_messages.unsubscribed_at', 'campaign_messages.complained_at', 'campaign_messages.failure_reason',
                'campaign_subscribers.id as person', 'campaign_subscribers.custom_fields',
            ])
            ->lazyById(static::CHUNK, 'campaign_messages.id', 'id');

        foreach ($messages as $message) {
            $row = static::row($message);

            if ($message->person === null) {
                static::add($gone, $row);

                continue;
            }

            $fields = is_string($message->custom_fields) ? json_decode($message->custom_fields, true) : null;
            $value = is_array($fields) ? ($fields[$field] ?? null) : null;

            if ($value === null) {
                static::add($without, $row);

                continue;
            }

            // As JSON, which keeps true, "true" and 1 apart as array keys.
            $key = json_encode($value, JSON_THROW_ON_ERROR);

            if (! isset($values[$key])) {
                if (count($values) >= static::FIELD_VALUES) {
                    throw CampaignsException::tooManyFieldValues($field, static::FIELD_VALUES);
                }

                $values[$key] = ['value' => is_scalar($value) ? $value : $key, 'counts' => static::ROW];
            }

            static::add($values[$key]['counts'], $row);
        }

        return [
            'field' => $field,
            'values' => array_map(fn (array $group): array => ['value' => $group['value'], ...$group['counts']], array_values($values)),
            'without' => $without,
            'gone' => $gone,
        ];
    }

    /**
     * Where the campaign's sending stands now: when the pump last ran (as
     * campaigns.cache_store remembers it), what is left to send, what waits
     * on the queue and since when, and how many jobs wait on the package's
     * queue in all (null when its connection can't tell).
     *
     * @return array{pump_last_run: ?string, pending: int, queued: int, stalled: int, oldest_queued_at: ?string, jobs_waiting: ?int}
     */
    public static function queue(Campaign $campaign): array
    {
        $messages = CampaignMessage::query()->where('campaign_id', $campaign->id);
        $queued = (clone $messages)->where('status', MessageStatus::Queued);

        $jobs = rescue(fn (): int => Queue::connection(config('campaigns.queue.connection'))
            ->size((string) config('campaigns.queue.name')));

        return [
            'pump_last_run' => PumpCampaignsAction::lastRun()?->toIso8601String(),
            'pending' => (clone $messages)->where('status', MessageStatus::Pending)->count(),
            'queued' => (clone $queued)->count(),
            'stalled' => (clone $queued)->where('claimed_at', '<', now()->subSeconds(PumpCampaignsAction::STALLED_AFTER))->count(),
            'oldest_queued_at' => (clone $queued)->orderBy('claimed_at')->first(['id', 'claimed_at'])?->claimed_at?->toIso8601String(),
            'jobs_waiting' => is_int($jobs) ? $jobs : null,
        ];
    }

    /**
     * What one message did, from its plain row.
     *
     * @return array<string, int>
     */
    protected static function row(object $message): array
    {
        return [
            'messages' => 1,
            'sends' => (int) ($message->sent_at !== null),
            'delivered' => (int) ($message->status === MessageStatus::Delivered->value),
            'hard_bounces' => (int) ($message->failure_reason === DeliveryFailure::HardBounce->value),
            'sender_blocked' => (int) ($message->failure_reason === DeliveryFailure::SenderBlocked->value),
            'complaints' => (int) ($message->complained_at !== null),
            'unsubscribes' => (int) ($message->unsubscribed_at !== null),
            'opened' => (int) ($message->opened_at !== null),
            'clicked' => (int) ($message->clicked_at !== null),
        ];
    }

    /**
     * @param  array<string, int>  $into
     * @param  array<string, int>  $row
     */
    protected static function add(array &$into, array $row): void
    {
        foreach ($row as $key => $count) {
            $into[$key] += $count;
        }
    }

    /**
     * The list ids a plain row stores as JSON.
     *
     * @return list<int>
     */
    protected static function listIds(mixed $stored): array
    {
        $ids = is_string($stored) ? json_decode($stored, true) : $stored;

        return is_array($ids) ? array_values(array_map(fn (mixed $id): int => (int) $id, $ids)) : [];
    }

    /**
     * The day a stored time falls on in the app's timezone. Eloquent reads a
     * stored time in PHP's default timezone, which Laravel sets from
     * app.timezone, so the stored date is already that day; the time is
     * converted only when the two differ.
     *
     * @return Closure(string): string
     */
    protected static function days(): Closure
    {
        $zone = (string) config('app.timezone', 'UTC');

        if ($zone === date_default_timezone_get()) {
            return fn (string $at): string => substr($at, 0, 10);
        }

        return fn (string $at): string => Date::parse($at)->setTimezone($zone)->toDateString();
    }

    /**
     * @param  array<string, array<string, int>>  $timeline
     * @param  array<string, int>  $row
     * @param  Closure(string): string  $days
     * @return array<string, array<string, int>>
     */
    protected static function timeline(array $timeline, object $message, array $row, Closure $days): array
    {
        $steps = [
            'sent' => $message->sent_at,
            'delivered' => $message->delivered_at,
            'failed' => $message->failed_at,
            'hard_bounces' => $row['hard_bounces'] === 1 ? $message->failed_at : null,
            'opened' => $message->opened_at,
            'clicked' => $message->clicked_at,
            'complaints' => $message->complained_at,
            'unsubscribes' => $message->unsubscribed_at,
        ];

        foreach ($steps as $step => $at) {
            if ($at !== null) {
                $day = $days((string) $at);
                $timeline[$day] ??= static::DAY;
                $timeline[$day][$step]++;
            }
        }

        return $timeline;
    }

    /**
     * Every open and click recorded about the campaign's messages, a
     * person's or a machine's; per link (the LINKS the most people clicked),
     * its label, the people who clicked it and its raw clicks, and how many
     * links there are in all; and per label (as many again), the people who
     * clicked any of its links, each email once, and how many labels there
     * are.
     *
     * The links are every address the email tracks in the languages it
     * went out in (trackedLinks()), each at 0 until clicked, so a link nobody
     * clicked reads as a result rather than as no link at all; a clicked
     * address that is none of them (a click recorded another way) is listed
     * too.
     *
     * A link's people are the emails with at least one person's click on
     * it. Raw clicks also count a person clicking again and a mail app
     * fetching a clicked link a second time: Gmail can, from Google's
     * network, with a browser's user agent, so its fetch is stored as a
     * person's click. The people are what to compare links by. The events
     * are read as plain rows, since hydrating each one outlasts a request at
     * hundreds of thousands.
     *
     * @return array{0: array{human: int, machine: int}, 1: array{human: int, machine: int}, 2: list<array{url: string, label: ?string, people: int, human: int, machine: int}>, 3: int, 4: list<array{label: string, people: int}>, 5: int}
     */
    protected static function events(Campaign $campaign): array
    {
        $messages = CampaignMessage::query()->select('id')->where('campaign_id', $campaign->id);

        $opens = ['human' => 0, 'machine' => 0];

        $counted = ProviderEvent::query()
            ->where('type', FeedbackType::Opened)
            ->whereIn('message_id', $messages)
            ->toBase()
            ->selectRaw('is_bot, count(*) as total')
            ->groupBy('is_bot')
            ->get();

        foreach ($counted as $row) {
            $opens[(bool) $row->is_bot ? 'machine' : 'human'] += (int) $row->total;
        }

        $clicks = ['human' => 0, 'machine' => 0];
        $links = [];
        $tracked = static::trackedLinks($campaign);
        $labelOf = $tracked->labels();
        $labels = array_fill_keys($labelOf, 0);

        foreach ($tracked->addresses() as $url) {
            $links[$url] = ['url' => $url, 'label' => $labelOf[$url] ?? null, 'people' => 0, 'human' => 0, 'machine' => 0];
        }

        // A block of emails at a time, so what is held is the links and one
        // block's pairs of link (and label) and email, never every pair the
        // campaign has.
        $blocks = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->toBase()
            ->select('id')
            ->lazyById(static::CHUNK, 'id')
            ->pluck('id')
            ->chunk(static::CHUNK);

        foreach ($blocks as $block) {
            // The emails of this block a person clicked each link from, and
            // each label's links; an email is in one block only, so the
            // blocks' counts add up.
            $people = $behind = [];

            $events = ProviderEvent::query()
                ->where('type', FeedbackType::Clicked)
                ->whereIn('message_id', $block->values()->all())
                ->toBase()
                ->select(['id', 'message_id', 'is_bot', 'payload'])
                ->lazyById(static::CHUNK, 'id');

            foreach ($events as $event) {
                $human = ! $event->is_bot;
                $who = $human ? 'human' : 'machine';
                $url = static::clickedUrl($event->payload);

                $clicks[$who]++;
                $links[$url] ??= ['url' => $url, 'label' => null, 'people' => 0, 'human' => 0, 'machine' => 0];
                $links[$url][$who]++;

                if ($human) {
                    $people[$url][(int) $event->message_id] = true;

                    if (isset($labelOf[$url])) {
                        $behind[$labelOf[$url]][(int) $event->message_id] = true;
                    }
                }
            }

            foreach ($people as $url => $emails) {
                $links[$url]['people'] += count($emails);
            }

            foreach ($behind as $label => $emails) {
                $labels[$label] += count($emails);
            }
        }

        usort($links, fn (array $a, array $b): int => [$b['people'], $b['human'], $b['machine'], $a['url']] <=> [$a['people'], $a['human'], $a['machine'], $b['url']]);

        // A label of digits is an int key, so each is read back as text.
        $labels = array_map(fn (int|string $label, int $people): array => ['label' => (string) $label, 'people' => $people], array_keys($labels), $labels);

        usort($labels, fn (array $a, array $b): int => $b['people'] <=> $a['people'] ?: strcmp($a['label'], $b['label']));

        return [$opens, $clicks, array_slice($links, 0, static::LINKS), count($links), array_slice($labels, 0, static::LINKS), count($labels)];
    }

    /**
     * The links the campaign's frozen email tracks in the languages its
     * emails went out in, by the address a click on each is stored under
     * (without a part that holds an address), so a link and its clicks are
     * one row: nothing while clicks aren't tracked, and a language nobody was
     * sent adds no link nobody could click. Which links are tracked is the
     * rule the freeze's link rows follow too (Tracking::untracked()).
     */
    protected static function trackedLinks(Campaign $campaign): TrackedLinks
    {
        if (! $campaign->track_clicks || $campaign->frozen_revision_id === null) {
            return TrackedLinks::none();
        }

        $revision = Revision::query()->with('contents')->find($campaign->frozen_revision_id);

        if (! $revision instanceof Revision || $revision->contents->isEmpty()) {
            return TrackedLinks::none();
        }

        // The emails that went out, or may have (an unclear send), never one
        // still waiting or skipped.
        $locales = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->where(fn (Builder $query): Builder => $query->whereNotNull('sent_at')->orWhere('status', MessageStatus::Unknown))
            ->toBase()
            ->distinct()
            ->pluck('locale');
        $contents = [];

        foreach ($locales as $locale) {
            $content = $revision->contentFor(is_string($locale) ? $locale : null);
            $contents[$content->id] = $content;
        }

        ksort($contents);

        return TrackedLinks::in(array_map(fn (RevisionContent $content): string => $content->html, $contents));
    }

    /**
     * The address a click's plain row stores in its JSON payload, or
     * "unknown".
     */
    protected static function clickedUrl(mixed $stored): string
    {
        $payload = is_string($stored) ? json_decode($stored, true) : $stored;
        $url = is_array($payload) ? ($payload['url'] ?? null) : null;

        return is_string($url) && $url !== '' ? $url : 'unknown';
    }

    /**
     * How the unsubscribes came, read from the consent record each one wrote
     * (its opt-out names the message), which outlives a forgotten person; an
     * unsubscribe with no such record (an import's) is "other".
     *
     * @param  list<string>  $uuids
     * @return array{one_click: int, page: int, provider: int, other: int}
     */
    protected static function unsubscribes(array $uuids): array
    {
        $sources = [
            UnsubscribeAction::ONE_CLICK => 'one_click',
            UnsubscribeAction::PAGE => 'page',
            UnsubscribeAction::PROVIDER => 'provider',
        ];

        $how = [];

        foreach (array_chunk($uuids, 500) as $chunk) {
            $records = ConsentRecord::query()
                ->where('action', ConsentAction::OptOut)
                ->whereIn('source', array_keys($sources))
                ->whereIn('meta->message', $chunk)
                ->orderBy('id')
                ->get(['id', 'source', 'meta']);

            foreach ($records as $record) {
                $uuid = $record->meta['message'] ?? null;

                if (is_string($uuid) && ! isset($how[$uuid])) {
                    $how[$uuid] = $sources[(string) $record->source];
                }
            }
        }

        $counts = array_count_values($how);

        return [
            'one_click' => $counts['one_click'] ?? 0,
            'page' => $counts['page'] ?? 0,
            'provider' => $counts['provider'] ?? 0,
            'other' => count($uuids) - count($how),
        ];
    }

    /**
     * A share in percent to three places, or null when there is nothing to
     * share out yet.
     */
    protected static function rate(int $count, int $of): ?float
    {
        return $of === 0 ? null : round($count * 100 / $of, 3);
    }
}
