<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Actions\ChangeEmailAction;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SunsetReason;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Reports\ListSummary;
use Mozex\Campaigns\Reports\SubscriberSummary;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Settings;
use Mozex\Campaigns\Tests\Fixtures\Member;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 14:30:00'));
    config()->set('campaigns.engagement.sunset_emails', 3);
});

/**
 * A subscriber and the campaign emails they got, one per campaign, whose
 * pixel loaded for someone: each delivered 20 days ago with its opens
 * tracked, unless given otherwise.
 *
 * @param  array<string, mixed>  $person
 * @param  list<array<string, mixed>>  $emails
 */
function personWhoGot(array $person, array $emails): Subscriber
{
    $subscriber = Subscriber::factory()->create(['first_mailed_at' => now()->subDays(60), ...$person]);

    foreach ($emails as $email) {
        CampaignMessage::factory()->for($subscriber)->create([
            'status' => MessageStatus::Delivered,
            'sent_at' => now()->subDays(20)->subMinute(),
            'delivered_at' => now()->subDays(20),
            'opens_tracked' => true,
            'reads_back' => true,
            'campaign_id' => Campaign::factory()->state(['pixel_seen_at' => now()->subDays(19)]),
            ...$email,
        ]);
    }

    return $subscriber->refresh();
}

/**
 * What the queries say about one subscriber: the reasons they are sunset
 * for, and whether they are sunset, not sunset and mailable.
 *
 * @return array{0: list<SunsetReason>, 1: bool, 2: bool, 3: bool}
 */
function sunsetInSql(Subscriber $subscriber): array
{
    $query = fn () => Subscriber::query()->whereKey($subscriber->id);

    return [
        array_values(array_filter(SunsetReason::cases(), fn (SunsetReason $reason): bool => Engagement::whereSunsetFor($query(), $reason)->exists())),
        Engagement::whereSunset($query())->exists(),
        Engagement::whereSunset($query(), false)->exists(),
        $query()->mailable()->exists(),
    ];
}

it('counts only the emails that could have shown a sign of reading and showed none, alike in PHP and in the database', function (string $driver): void {
    useDatabase($driver);
    $unseen = Campaign::factory()->create();

    $three = [[], [], []];
    $day = fn (int $days) => now()->subDays($days);
    // The first moment whose 7 days haven't ended by last midnight.
    $tooRecent = now()->startOfDay()->subDays(7);
    $each = fn (array $email): array => [$email, $email, $email];

    $cases = [
        'three ignored, never engaged' => [[], $three, 3, SunsetReason::IgnoredEmails],
        'two ignored' => [[], [[], []], 2, null],
        'none on record' => [[], [], 0, null],
        'opened 400 days ago, three since' => [['last_opened_at' => $day(400)], $three, 3, SunsetReason::IgnoredEmails],
        'clicked since two of them' => [['last_clicked_at' => $day(400)], [['delivered_at' => $day(401)], ['delivered_at' => $day(402)], [], []], 2, null],
        'active in the app since two of them' => [['last_active_at' => $day(400)], [['delivered_at' => $day(401)], ['delivered_at' => $day(402)], [], []], 2, null],
        'one in the second of the last engagement, which is no later' => [['last_opened_at' => $day(400)], [['delivered_at' => $day(400)], [], []], 2, null],
        'one a second after it' => [['last_opened_at' => $day(400)], [['delivered_at' => $day(400)->addSecond()], [], []], 3, SunsetReason::IgnoredEmails],
        'active 200 days ago, five ignored since' => [['last_active_at' => $day(200)], [...$three, [], []], 5, null],
        'engaged 30 days ago, three ignored since' => [['last_opened_at' => $day(30)], $three, 3, null],
        'one whose days aren\'t over' => [[], [[], [], ['delivered_at' => $tooRecent]], 2, null],
        'one whose days ended last midnight' => [[], [[], [], ['delivered_at' => $tooRecent->copy()->subSecond()]], 3, SunsetReason::IgnoredEmails],
        'sent long ago, delivered yesterday' => [[], $each(['sent_at' => $day(20), 'delivered_at' => $day(1)]), 0, null],
        'their opens untracked' => [[], $each(['opens_tracked' => false]), 0, null],
        'sent before that was recorded' => [[], $each(['opens_tracked' => null]), 0, null],
        'one whose reading is unknown' => [[], [[], [], ['reading_unknown_at' => $day(20)]], 2, null],
        'no delivery from a service that reports them' => [[], $each(['status' => MessageStatus::Sent, 'delivered_at' => null]), 0, null],
        'sent through a driver that reported none then' => [[], $each(['status' => MessageStatus::Sent, 'delivered_at' => null, 'reads_back' => false]), 3, SunsetReason::IgnoredEmails],
        'sent yesterday through one' => [[], $each(['status' => MessageStatus::Sent, 'delivered_at' => null, 'reads_back' => false, 'sent_at' => $day(1)]), 0, null],
        'sent, whether deliveries were reported not recorded' => [[], $each(['status' => MessageStatus::Sent, 'delivered_at' => null, 'reads_back' => null]), 0, null],
        'one whose own open is dated before its delivery' => [['last_opened_at' => $day(400)], [[], [], ['opened_at' => $day(400)]], 2, null],
        'one clicked so' => [['last_clicked_at' => $day(400)], [[], [], ['clicked_at' => $day(400)]], 2, null],
        'one of a campaign nobody\'s pixel loaded for' => [[], [[], [], ['campaign_id' => $unseen->id]], 2, null],
        'bounced after its delivery' => [[], $each(['status' => MessageStatus::Failed, 'failed_at' => $day(19)]), 0, null],
        'skipped' => [[], $each(['status' => MessageStatus::Skipped, 'sent_at' => null, 'delivered_at' => null]), 0, null],
        'unclear whether they went' => [[], $each(['status' => MessageStatus::Unknown, 'sent_at' => null, 'delivered_at' => null]), 0, null],
        'silent for the months too, which comes first' => [['first_mailed_at' => now()->subMonths(13)], $three, 3, SunsetReason::Time],
        'silent for the months alone' => [['first_mailed_at' => now()->subMonths(13)], [], 0, SunsetReason::Time],
    ];

    foreach ($cases as $name => [$person, $emails, $ignored, $reason]) {
        $subscriber = personWhoGot($person, $emails);

        expect(Engagement::ignoredEmails([$subscriber]))->toBe([$subscriber->id => $ignored], $name)
            ->and(Engagement::sunsetReason($subscriber))->toBe($reason, $name)
            ->and($subscriber->isMailable())->toBe($reason === null, $name)
            ->and(sunsetInSql($subscriber))->toBe([$reason === null ? [] : [$reason], $reason !== null, $reason === null, $reason === null], $name);
    }
})->with('databases');

it('moves the count at midnight in the app\'s timezone, so a count approved during the day still holds', function (): void {
    $subscriber = personWhoGot([], [[], [], ['delivered_at' => Carbon::parse('2026-06-10 09:15:00')]]);
    $countAt = function (string $at) use ($subscriber): int {
        $this->travelTo(Carbon::parse($at));

        return Engagement::ignoredEmails([$subscriber])[$subscriber->id];
    };

    expect($countAt('2026-06-17 09:14:00'))->toBe(2)
        // Exactly 7 days on, and for the rest of that day.
        ->and($countAt('2026-06-17 09:15:01'))->toBe(2)
        ->and($countAt('2026-06-17 23:59:59'))->toBe(2)
        ->and($countAt('2026-06-18 00:00:00'))->toBe(3)
        ->and($countAt('2026-06-18 23:59:59'))->toBe(3);
});

it('keeps a count approved in the morning until midnight, whoever crosses a limit during the day', function (string $driver): void {
    useDatabase($driver);
    $this->travelTo(Carbon::parse('2026-06-15 09:00:00'));
    sendFromExample();
    $list = CampaignList::factory()->create(['key' => 'news']);
    $on = fn (Subscriber $subscriber) => Subscription::factory()->for($list, 'list')->for($subscriber)->create();
    $three = [[], [], []];

    // Silent for active_days, for the sunset's months, and a third email's
    // days over, each from 14:00 on.
    $on(personWhoGot(['last_opened_at' => now()->subDays(365)->setTime(14, 0)], $three));
    $on(personWhoGot(['first_mailed_at' => now()->subMonthsNoOverflow(12)->setTime(14, 0)], []));
    $on(personWhoGot([], [[], [], ['delivered_at' => now()->subDays(7)->setTime(14, 0)]]));
    $on(personWhoGot([], []));

    $audience = new CampaignAudience([$list->id], AudienceDefinition::fromStored(null));
    $counted = function (string $at) use ($audience): array {
        $this->travelTo(Carbon::parse($at));
        $frozen = $audience->each(fn () => null);

        return [$audience->preview()->recipients, $frozen, Subscriber::query()->get()->filter->isMailable()->count()];
    };

    expect($counted('2026-06-15 09:00:00'))->toBe([4, 4, 4])
        ->and($counted('2026-06-15 15:00:00'))->toBe([4, 4, 4])
        ->and($counted('2026-06-15 23:59:59'))->toBe([4, 4, 4])
        ->and($counted('2026-06-16 00:00:00'))->toBe([1, 1, 1]);
})->with('databases');

it('counts nobody out unless the setting is a whole number above 0', function (mixed $setting, ?int $limit): void {
    config()->set('campaigns.engagement.sunset_emails', $setting);
    $subscriber = personWhoGot([], [[], [], [], []]);

    expect(Engagement::sunsetEmails())->toBe($limit)
        ->and($subscriber->isSunset())->toBe($limit !== null)
        ->and(sunsetInSql($subscriber))->toBe([$limit === null ? [] : [SunsetReason::IgnoredEmails], $limit !== null, $limit === null, $limit === null]);
})->with([
    'unset' => [null, null],
    'none' => [0, null],
    'below none' => [-1, null],
    'true' => [true, null],
    'false' => [false, null],
    'words' => ['three', null],
    'blank' => ['', null],
    'a fraction' => [2.5, null],
    'one' => [1, 1],
    'a number an environment gives as text' => ['4', 4],
]);

it('stands alone when no number of months is set', function (): void {
    config()->set('campaigns.engagement.sunset_months', null);

    expect(personWhoGot(['first_mailed_at' => now()->subYears(5)], [[], [], []]))->isSunset()->toBeTrue()
        ->and(sunsetInSql(personWhoGot(['first_mailed_at' => now()->subYears(5)], [[], []])))->toBe([[], false, true, true]);
});

it('ends and starts the count again at any sign of life', function (string $sign): void {
    $subscriber = personWhoGot([], [[], [], []]);
    $before = [$subscriber->isSunset(), sunsetInSql($subscriber)[1]];

    $sign === 'activity'
        ? app(Campaigns::class)->recordActivity($subscriber)
        : $subscriber->forceFill([$sign => now()])->save();
    $subscriber->refresh();

    expect($before)->toBe([true, true])
        ->and($subscriber->isSunset())->toBeFalse()
        ->and(sunsetInSql($subscriber))->toBe([[], false, true, true])
        ->and(Engagement::ignoredEmails([$subscriber]))->toBe([$subscriber->id => 0]);

    // Silent again a year later, the three from before stay behind it.
    $this->travel(366)->days();
    CampaignMessage::factory()->for($subscriber)->for(Campaign::factory()->state(['pixel_seen_at' => now()]))->create(['status' => MessageStatus::Delivered, 'sent_at' => now()->subDays(9), 'delivered_at' => now()->subDays(9), 'opens_tracked' => true]);

    expect(Engagement::ignoredEmails([$subscriber]))->toBe([$subscriber->id => 1]);
})->with(['last_opened_at', 'last_clicked_at', 'activity']);

it('says in a preview who was dropped for which reason, adding up, as the lists, the filter and a start count them', function (string $driver): void {
    useDatabase($driver);
    $list = CampaignList::factory()->create(['key' => 'news']);
    $on = fn (Subscriber $subscriber): Subscriber => tap($subscriber, fn () => Subscription::factory()->for($list, 'list')->for($subscriber)->create());

    $ignored = $on(personWhoGot([], [[], [], []]));
    $on(personWhoGot(['opted_out_at' => now()], [[], [], []]));
    $on(personWhoGot(['blocked_at' => now(), 'blocked_reason' => BlockReason::HardBounce], [[], [], []]));
    $time = $on(personWhoGot(['first_mailed_at' => now()->subYears(2)], []));
    $both = $on(personWhoGot(['first_mailed_at' => now()->subYears(2)], [[], [], []]));
    $reader = $on(personWhoGot(['last_opened_at' => now()->subDays(40)], [[], [], []]));
    $two = $on(personWhoGot([], [[], []]));

    $audience = new CampaignAudience([$list->id], AudienceDefinition::fromStored(null));
    $preview = $audience->preview()->toArray();
    $frozen = [];
    $audience->each(function (Subscriber $subscriber) use (&$frozen): void {
        $frozen[] = $subscriber->id;
    });
    $filtered = fn (bool $sunset): array => SubscriberFilters::fromArray(['sunset' => $sunset, 'blocked' => false, 'opted_out' => false])->apply(Subscriber::query())->orderBy('id')->pluck('id')->all();

    expect($preview['dropped'])->toBe(['blocked' => 1, 'opted_out' => 1, 'sunset' => 3, 'undeliverable' => 0, 'shared_inbox' => 0])
        ->and($preview['sunset_by'])->toBe(['time' => 2, 'ignored_emails' => 1])
        ->and($preview['recipients'] + array_sum($preview['dropped']))->toBe($preview['targeted'])
        ->and($frozen)->toBe([$reader->id, $two->id])
        ->and($preview['recipients'])->toBe(2)
        ->and(ListSummary::rows([$list])[0]['mailable'])->toBe(2)
        ->and($filtered(true))->toBe([$ignored->id, $time->id, $both->id])
        ->and($filtered(false))->toBe([$reader->id, $two->id]);

    // Off, they are mailed again, and the preview splits nothing.
    config()->set('campaigns.engagement.sunset_emails', null);

    expect($audience->preview()->toArray())
        ->recipients->toBe(3)
        ->sunset_by->toBe(['time' => 2, 'ignored_emails' => 0]);
})->with('databases');

it('shows a person\'s ignored emails and why they are sunset, a page of them with one more query', function (): void {
    $people = [
        personWhoGot([], [[], [], []]),
        personWhoGot(['first_mailed_at' => now()->subYears(2)], [[]]),
        personWhoGot(['last_opened_at' => now()->subDays(40)], [[], []]),
    ];
    $shown = fn (array $row): array => [$row['sunset'], $row['sunset_reason'], $row['ignored_emails'], $row['mailable']];

    $load = fn () => Subscriber::query()->with('subscriptions')->orderBy('id')->get();
    $one = $load()->take(1);
    $all = $load();
    // Read once a request, before either.
    Settings::current()->load();
    DB::enableQueryLog();
    SubscriberSummary::rows($one);
    $forOne = count(DB::getQueryLog());
    DB::flushQueryLog();
    $rows = SubscriberSummary::rows($all);

    expect(array_map($shown, $rows))->toBe([
        [true, 'ignored_emails', 3, false],
        [true, 'time', 1, false],
        [false, null, 2, true],
    ])
        ->and(count(DB::getQueryLog()))->toBe($forOne)
        ->and($shown(SubscriberSummary::detail($people[0])))->toBe([true, 'ignored_emails', 3, false]);

    // The count is shown while the setting is off, to choose it by.
    config()->set('campaigns.engagement.sunset_emails', null);

    expect($shown(SubscriberSummary::detail($people[0])))->toBe([false, null, 3, true]);
});

it('starts again for a contact who becomes a record of the app, from the day the record was made', function (string $driver): void {
    useDatabase($driver);
    $contact = fn (string $email): Subscriber => personWhoGot(['email' => $email], [[], [], []]);
    $registers = $contact('registers@example.com');
    $longAgo = $contact('long-ago@example.com');
    $waiting = $contact('waiting@example.com');

    Member::query()->create(['email' => 'registers@example.com']);
    // An account from before the emails, linked by a sync of the records the
    // app had: they ignored them as a customer too.
    Member::withoutEvents(fn () => Member::query()->create(['email' => 'long-ago@example.com', 'created_at' => now()->subDays(700)]));
    // One that can't join yet, so its address isn't proved.
    $unproved = Member::query()->create(['email' => 'waiting@example.com', 'banned_at' => now()]);
    $this->artisan('campaigns:sync-list', ['list' => 'members', '--force' => true])->assertSuccessful();

    expect([$registers->refresh()->isSunset(), $longAgo->refresh()->isSunset(), $waiting->refresh()->isSunset()])->toBe([false, true, true])
        ->and($registers->subscribable_id)->not->toBeNull()
        ->and($registers->last_active_at)->toEqual(now())
        ->and($longAgo->subscribable_id)->not->toBeNull()
        ->and($longAgo->last_active_at)->toEqual(now()->subDays(700))
        ->and($waiting->subscribable_id)->toBeNull();

    $this->travel(3)->days();
    $unproved->update(['banned_at' => null]);

    expect($waiting->refresh()->isSunset())->toBeFalse();
})->with('databases');

it('carries the count over with the person to a new address', function (string $driver): void {
    useDatabase($driver);
    $move = fn (Subscriber $subscriber, string $to): Subscriber => app(ChangeEmailAction::class)->execute($subscriber, $to, new ConsentContext('account'))->refresh();
    $campaign = Campaign::factory()->create(['pixel_seen_at' => now()]);

    $simple = $move(personWhoGot([], [[], [], []]), 'simple@example.com');

    // The old address stays blocked behind, so the person moves to a new row.
    $blocked = personWhoGot(['blocked_at' => now(), 'blocked_reason' => BlockReason::HardBounce], [[], [], []]);
    $toNewRow = $move($blocked, 'new-row@example.com');

    // Onto a row with emails of its own: one campaign reached both, and
    // counts once.
    $from = personWhoGot([], [['campaign_id' => $campaign->id], []]);
    personWhoGot(['email' => 'joined@example.com'], [['campaign_id' => $campaign->id]]);
    $joined = $move($from, 'joined@example.com');

    // The other row's own reading counts for the person they are.
    $ignoring = personWhoGot([], [[], [], []]);
    personWhoGot(['email' => 'reader@example.com', 'last_opened_at' => now()->subDays(5)], []);
    $reads = $move($ignoring, 'reader@example.com');

    expect(Engagement::ignoredEmails([$simple, $toNewRow, $joined, $reads]))->toEqual([$simple->id => 3, $toNewRow->id => 3, $joined->id => 2, $reads->id => 0])
        ->and($toNewRow->id)->not->toBe($blocked->id)
        ->and([$simple->isSunset(), $toNewRow->isSunset(), $joined->isSunset(), $reads->isSunset()])->toBe([true, true, false, false]);
})->with('databases');
