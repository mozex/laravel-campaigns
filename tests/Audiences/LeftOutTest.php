<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Actions\StartCampaignAction;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Reports\ListSummary;
use Mozex\Campaigns\Reports\SubscriberSummary;

beforeEach(fn () => sendFromExample());

/**
 * 200 people of every sort, at random but the same for a seed: few names on
 * few domains, so Gmail inboxes are shared and stopped in every way, with
 * every fact a verdict rests on, some on a second list and some on none.
 *
 * @return array{0: CampaignList, 1: CampaignList}
 */
function crowd(int $seed): array
{
    mt_srand($seed);
    [$news, $offers] = CampaignList::factory()->count(2)->create();
    $one = fn (array $of): mixed => $of[mt_rand(0, count($of) - 1)];

    Domain::factory()->dead()->create(['domain' => 'old-shop.io']);
    Domain::factory()->create(['domain' => 'kept.test', 'state' => DomainState::Reserved]);
    Domain::factory()->create(['domain' => 'once.io', 'state' => DomainState::DeadOnce]);
    Domain::factory()->create(['domain' => 'gmail.com', 'provider' => 'gmail']);

    foreach (range(1, 200) as $i) {
        $name = $one(['ann', 'a.nn', 'bob', 'b.ob', 'b.o.b', 'cat', 'dan', 'd.an', 'eve', 'e.ve', 'fay', 'gil', 'g.il', 'hal', 'ivy', 'i.vy']);
        $person = subscriberOn($one([[$news], [$news], [$news, $offers], [$offers], []]), [
            'email' => "{$name}+{$i}@".$one(['gmail.com', 'gmail.com', 'gmail.com', 'googlemail.com', 'old-shop.io', 'kept.test', 'once.io', 'company.io']),
            'opted_out_at' => mt_rand(0, 19) ? null : now()->subDay(),
            'blocked_at' => mt_rand(0, 24) ? null : now()->subDay(),
            'first_mailed_at' => mt_rand(0, 14) ? null : now()->subYears(2),
        ]);
        $person->forceFill([
            'address_state' => $one(['pass', 'pass', 'warn', 'fail', null]),
            'address_checked_at' => $one([now(), now(), now(), null]),
            'proven_at' => mt_rand(0, 3) ? null : now()->subDays(mt_rand(1, 900)),
        ])->save();

        // As a row from before the 1.1 migration stands until a check.
        if (mt_rand(0, 19) === 0) {
            Subscriber::query()->whereKey($person->id)->toBase()->update(['domain' => null, 'inbox' => null]);
        }
    }

    return [$news, $offers];
}

it('mails the people the preview, the list, the freeze and each person\'s own answer agree on', function (string $driver, bool $leavesOut): void {
    useDatabase($driver);
    config()->set('campaigns.addresses.leave_out_undeliverable', $leavesOut);

    foreach ([3, 4] as $seed) {
        Campaign::query()->delete();
        CampaignList::query()->delete();
        Subscriber::query()->delete();
        Domain::query()->delete();
        [$news, $offers] = crowd($seed);

        // The verified order, whose freeze reads everyone twice.
        $campaign = Campaign::factory()->create(['target_lists' => [$news->id, $offers->id], 'send_order' => SendOrder::Verified]);
        Revision::factory()->of($campaign)->withContent()->create();
        $audience = CampaignAudience::for($campaign);
        $preview = $audience->preview();

        // Worked out by hand, one person at a time.
        $mailable = $audience->targeted()->orderBy('id')->with('subscriptions')->get()->filter(fn (Subscriber $person): bool => $person->isMailable());
        $mailed = $mailable->unique(fn (Subscriber $person): string => $person->inbox ?? "alone {$person->id}")->pluck('id')->values()->all();
        $undeliverable = $leavesOut ? Verdicts::where($audience->targeted()->notStopped(), AddressVerdict::Undeliverable)->count() : 0;

        expect($preview->recipients)->toBe(count($mailed))
            ->and($preview->recipients + array_sum($preview->dropped))->toBe($preview->targeted)
            ->and($preview->dropped)->undeliverable->toBe($undeliverable)->shared_inbox->toBeGreaterThan($leavesOut ? 10 : 20)
            ->and($audience->recipients()->orderBy('id')->pluck('id')->all())->toBe($mailable->pluck('id')->values()->all())
            ->and($audience->forecaster()?->forecast()->recipients)->toBe(count($mailed))
            ->and(array_column(SubscriberSummary::rows($audience->targeted()->orderBy('id')->with('subscriptions')->get()), 'mailable'))
            ->toBe($audience->targeted()->orderBy('id')->get()->map(fn (Subscriber $person): bool => $mailable->contains($person))->all())
            ->and($leavesOut ? $undeliverable : 1)->toBeGreaterThan(0);

        // A list's mailable is what a campaign to it alone would reach.
        $lists = array_column(ListSummary::rows([$news, $offers]), 'mailable', 'key');

        foreach ([$news, $offers] as $list) {
            expect($lists[$list->key])->toBe(CampaignAudience::for(Campaign::factory()->create(['target_lists' => [$list->id]]))->preview()->recipients);
        }

        app(StartCampaignAction::class)->execute($campaign, $preview->recipients);

        expect($campaign->refresh()->status)->toBe(CampaignStatus::Sending)
            ->and(CampaignMessage::query()->where('campaign_id', $campaign->id)->orderBy('subscriber_id')->pluck('subscriber_id')->all())->toBe($mailed);
    }
})->with('databases')->with(['left out' => true, 'mailed' => false]);

it('mails someone on two of its lists once, however large they are', function (string $driver): void {
    useDatabase($driver);
    [$news, $offers] = CampaignList::factory()->count(2)->create();
    $now = now()->format('Y-m-d H:i:s');

    // The shape that MySQL, once its statistics show it, reads the lists
    // another way for: thousands of people, one in five on both lists, some
    // opted out, some on dead domains among hundreds.
    foreach (array_chunk(range(1, 20_000), 2_000) as $chunk) {
        Subscriber::query()->toBase()->insert(array_map(function (int $i) use ($now): array {
            $domain = $i % 10 < 6 ? 'gmail.com' : 'host'.($i % 500).'.io';

            return [
                'email' => "person{$i}@{$domain}",
                'domain' => $domain,
                'inbox' => $domain === 'gmail.com' ? "person{$i}@gmail.com" : null,
                'opted_out_at' => $i % 10 === 0 ? $now : null,
                'address_checked_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }, $chunk));
    }

    $ids = Subscriber::query()->orderBy('id')->pluck('id');
    $on = fn (CampaignList $list, int $id): array => ['list_id' => $list->id, 'subscriber_id' => $id, 'status' => 'subscribed', 'basis' => 'consent', 'source' => 'form', 'created_at' => $now, 'updated_at' => $now];

    foreach ($ids->chunk(2_000) as $chunk) {
        Subscription::query()->toBase()->insert([...$chunk->map(fn (int $id): array => $on($news, $id)), ...$chunk->filter(fn (int $id): bool => $id % 5 === 0)->map(fn (int $id): array => $on($offers, $id))]);
    }

    Domain::query()->toBase()->insert(array_map(fn (int $i): array => ['domain' => "host{$i}.io", 'state' => $i < 10 ? 'dead' : 'mail', 'created_at' => $now, 'updated_at' => $now], range(0, 499)));
    DB::statement($driver === 'mysql' ? 'analyze table campaign_subscribers, campaign_domains, campaign_list_subscriptions' : 'analyze');
    $earlier = Campaign::factory()->count(2)->create();

    foreach ([null, ['filters' => ['campaigns' => $earlier->map(fn (Campaign $campaign): array => ['campaign' => $campaign->key, 'outcome' => 'not_received'])->all()]]] as $audience) {
        $audience = new CampaignAudience([$news->id, $offers->id], AudienceDefinition::fromStored($audience));

        // 2,000 opted out, 160 on dead domains.
        expect($audience->recipients()->count())->toBe(17_840)
            ->and($audience->targeted()->count())->toBe(20_000)
            ->and($audience->preview()->recipients)->toBe(17_840);

        foreach ([AddressVerdict::Unknown, AddressVerdict::Risky, AddressVerdict::Proven] as $verdict) {
            expect(Verdicts::where($audience->recipients(), $verdict)->count())->toBe($verdict === AddressVerdict::Unknown ? 17_840 : 0);
        }
    }
})->with('databases');

it('mails nobody twice whatever an audience of the app makes of the query', function (): void {
    $list = CampaignList::factory()->create();
    subscriberOn([$list], ['email' => 'ann@example.com']);
    subscriberOn([$list], ['email' => 'bob@example.com']);
    $audience = new class([$list->id], AudienceDefinition::fromStored(null)) extends CampaignAudience
    {
        public function targeted(): Builder
        {
            $query = parent::targeted();

            return $query->join(DB::raw('(select 1 as twice union all select 2) as twice'), fn (JoinClause $join) => $join->whereRaw('1 = 1'));
        }
    };

    expect($audience->recipients()->count())->toBe(4)
        ->and($audience->preview()->recipients)->toBe(2)
        ->and($audience->each(fn () => null))->toBe(2);
});

it('tells the undeliverable from everyone else the same way in both queries', function (string $driver): void {
    useDatabase($driver);
    crowd(5);
    $ids = fn ($query): array => $query->orderBy('id')->pluck('id')->all();

    $undeliverable = $ids(Verdicts::where(Subscriber::query(), AddressVerdict::Undeliverable));
    $rest = $ids(Verdicts::whereNotUndeliverable(Subscriber::query()));

    expect($undeliverable)->not->toBeEmpty()
        ->and($rest)->toBe($ids(Subscriber::query()->whereKeyNot($undeliverable)))
        ->and(Subscriber::query()->orderBy('id')->get()->filter(fn (Subscriber $person): bool => Verdicts::isUndeliverable($person))->pluck('id')->values()->all())->toBe($undeliverable)
        ->and($ids(GmailInboxes::whereNotStopped(Subscriber::query())))->toBe(Subscriber::query()->orderBy('id')->get()
        ->filter(fn (Subscriber $person): bool => ! in_array(true, GmailInboxes::suppression($person), true) || ($person->inbox === null))->pluck('id')->values()->all());
})->with('databases');

it('leaves nobody out before a check, nor in an app that hasn\'t run the 1.1 migration', function (string $driver): void {
    useDatabase($driver);
    $list = CampaignList::factory()->create();
    Domain::factory()->dead()->create(['domain' => 'old-shop.io']);
    subscriberOn([$list], ['email' => 'jo@old-shop.io']);
    subscriberOn([$list], ['email' => 'ann.lee@gmail.com']);
    Subscriber::factory()->optedOut()->create(['email' => 'annlee@gmail.com']);
    $mailable = fn (): int => ListSummary::rows([$list])[0]['mailable'];
    $audience = CampaignAudience::for(Campaign::factory()->create(['target_lists' => [$list->id]]));

    // Written with their addresses, the inboxes are known at once; a
    // verdict needs a check.
    expect($mailable())->toBe(1)
        ->and($audience->preview()->dropped)->toMatchArray(['undeliverable' => 0, 'shared_inbox' => 1])
        ->and(AddressScope::list($list)->query()->notStopped()->count())->toBe(2);

    // Rows from before the migration hold none until a check reads them.
    Subscriber::query()->toBase()->update(['domain' => null, 'inbox' => null]);
    expect($mailable())->toBe(2);

    withoutAddressStub();

    expect($mailable())->toBe(2)
        ->and($audience->preview())->recipients->toBe(2)->dropped->toMatchArray(['undeliverable' => 0, 'shared_inbox' => 0])
        ->and($audience->each(fn () => null))->toBe(2)
        ->and(Subscriber::query()->where('email', 'ann.lee@gmail.com')->sole()->isMailable())->toBeTrue()
        ->and(SubscriberSummary::state(Subscriber::query()->where('email', 'annlee@gmail.com')->sole()))->toMatchArray(['mailable' => false, 'inbox_stopped' => false]);
})->with('databases');
