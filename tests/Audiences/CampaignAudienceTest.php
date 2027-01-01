<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Mozex\Campaigns\Actions\StartCampaignAction;
use Mozex\Campaigns\Addresses\Forecaster;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\SavedAudience;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Reports\CampaignReport;
use Mozex\Campaigns\Sending\StopLoss;
use Mozex\Campaigns\Tests\Fixtures\Member;
use Mozex\Campaigns\Tests\Fixtures\MembersInCountry;

beforeEach(fn () => sendFromExample());

describe('the audience', function (): void {
    it('previews exactly the recipients a start freezes', function (string $driver): void {
        useDatabase($driver);
        $this->freezeTime();
        [$news, $offers, $other] = CampaignList::factory()->count(3)->create();
        $members = CampaignList::factory()->dynamic()->create(['key' => 'members']);

        $both = subscriberOn([$news, $offers], ['email' => 'both@gmail.com', 'locale' => 'fr', 'last_clicked_at' => now()->subDays(10)]);
        subscriberOn([$news], ['email' => 'pending@example.com'], SubscriptionStatus::Pending);
        subscriberOn([$news], ['email' => 'off-list@example.com'], SubscriptionStatus::Unsubscribed);
        subscriberOn([$other], ['email' => 'elsewhere@example.com']);
        subscriberOn([$news])->forceFill(['opted_out_at' => now(), 'blocked_at' => now()])->save();
        subscriberOn([$offers], ['opted_out_at' => now()]);
        subscriberOn([$news], ['first_mailed_at' => now()->subYears(2), 'last_opened_at' => now()->subYears(2)]);
        $active = subscriberOn([$offers], ['email' => 'active@outlook.com', 'locale' => null, 'last_active_at' => now()->subDays(200)]);
        $silent = subscriberOn([$news], ['email' => 'silent@yahoo.co.uk', 'locale' => 'fr']);
        $member = subscriberOn([$members], ['email' => 'member@icloud.com']);

        // No mail can reach these two, the second by its name alone.
        Domain::factory()->dead()->create(['domain' => 'old-shop.io']);
        subscriberOn([$news], ['email' => 'jo@old-shop.io'])->forceFill(['address_checked_at' => now()])->save();
        subscriberOn([$offers], ['email' => 'x@gmail.com'])->forceFill(['address_checked_at' => now(), 'address_state' => 'fail'])->save();
        // One inbox twice, mailed once; and one that another address, on no
        // list, opted out of.
        $sam = subscriberOn([$offers], ['email' => 'sam.lee@gmail.com', 'locale' => 'en']);
        subscriberOn([$news], ['email' => 'samlee+news@gmail.com', 'locale' => 'fr']);
        Subscriber::factory()->optedOut()->create(['email' => 'kim.b@gmail.com']);
        subscriberOn([$news], ['email' => 'kimb@gmail.com']);

        $campaign = Campaign::factory()->create(['target_lists' => [$news->id, $offers->id, $members->id]]);
        Revision::factory()->of($campaign)->withContent()->create();
        $preview = CampaignAudience::for($campaign)->preview();

        app(StartCampaignAction::class)->execute($campaign, $preview->recipients);
        $messages = CampaignMessage::query()->orderBy('position')->get();
        $byList = [$news->key => 2, $offers->key => 3, 'members' => 1];
        ksort($byList);

        expect(Arr::except($preview->toArray(), 'forecast'))->toBe([
            'recipients' => 5,
            'targeted' => 12,
            'dropped' => ['blocked' => 1, 'opted_out' => 1, 'sunset' => 1, 'undeliverable' => 2, 'shared_inbox' => 2],
            'sunset_by' => ['time' => 1, 'ignored_emails' => 0],
            'by_list' => $byList,
            'by_locale' => ['en' => 2, 'fr' => 2, 'none' => 1],
            'by_tier' => ['engaged' => 1, 'active' => 1, 'silent' => 3],
            'by_provider' => ['gmail' => 2, 'microsoft' => 1, 'yahoo' => 1, 'apple' => 1, 'other' => 0],
            'by_verdict' => ['proven' => 0, 'likely' => 0, 'unknown' => 0, 'risky' => 0, 'undeliverable' => 0, 'unchecked' => 5],
            'unmatched_emails' => 0,
            'waiting' => 0,
        ])
            ->and($campaign->fresh())
            ->status->toBe(CampaignStatus::Sending)
            ->recipient_count->toBe(5)
            ->and($messages->pluck('subscriber_id')->sort()->values()->all())->toEqual(collect([$both, $active, $silent, $member, $sam])->pluck('id')->sort()->values()->all())
            ->and($messages->firstWhere('subscriber_id', $both->id))
            ->list_ids->toEqual([$news->id, $offers->id])
            ->email->toBe('both@gmail.com')
            ->locale->toBe('fr')
            ->status->toBe(MessageStatus::Pending);
    })->with('databases');

    it('forecasts the emails a start freezes, each with the risk the freeze keeps, in the order they go', function (string $driver, SendOrder $order, ?float $holdBack): void {
        useDatabase($driver);
        // Everyone, the undeliverable too, whose chances count the most.
        config()->set(['campaigns.pace.first_day' => 40, 'campaigns.addresses.leave_out_undeliverable' => false]);
        [$news, $offers] = CampaignList::factory()->count(2)->create();
        Domain::factory()->dead()->create(['domain' => 'old-shop.io']);
        Domain::factory()->create(['domain' => 'typo.io', 'state' => DomainState::AddressOnly]);
        Domain::factory()->create(['domain' => 'company.io', 'check_after' => now()->subHour()]);
        Domain::factory()->create(['domain' => 'yahoo.com', 'provider' => 'yahoo']);
        mt_srand(5);

        // People of every tier, provider, verdict and reason, in no order.
        foreach (range(1, 150) as $i) {
            $person = subscriberOn(mt_rand(0, 1) ? [$news] : [$news, $offers], [
                'email' => "p{$i}@".['gmail.com', 'yahoo.com', 'outlook.com', 'company.io', 'old-shop.io', 'typo.io'][mt_rand(0, 5)],
                'last_clicked_at' => [null, now()->subDays(10), now()->subDays(200)][mt_rand(0, 2)],
            ]);
            $state = ['pass', 'pass', 'warn', 'fail', null][mt_rand(0, 4)];
            $person->forceFill([
                'address_state' => $state,
                'address_reasons' => $state === 'warn' ? [['role', 'gibberish', 'test_name'][mt_rand(0, 2)]] : ($state === 'fail' ? ['gmail_name'] : []),
                'address_checked_at' => $state === null ? null : now(),
                'proven_at' => mt_rand(0, 3) ? null : now()->subDays(mt_rand(1, 900)),
                'failed_at' => mt_rand(0, 9) ? null : now()->subDays(mt_rand(1, 900)),
            ])->save();
        }

        // Some business domains' mail goes to Google's servers, which the
        // verified order's turns go by.
        Domain::query()->where('domain', 'company.io')->update(['mail_provider' => 'gmail']);

        $campaign = Campaign::factory()->create(['target_lists' => [$news->id, $offers->id], 'send_order' => $order, 'order_settings' => ['hold_back' => $holdBack]]);
        Revision::factory()->of($campaign)->withContent()->create();
        $preview = CampaignAudience::for($campaign)->preview();
        $groups = CampaignAudience::for($campaign)->forecaster()->groups();

        app(StartCampaignAction::class)->execute($campaign, $preview->recipients);
        $messages = CampaignMessage::query()->orderBy('position')->get();
        $window = $preview->forecast->window;
        $stretch = $messages->slice($window['from'] - 1, $window['emails']);
        $sent = 150 - $preview->waiting;

        expect($preview->recipients)->toBe(150)
            ->and($preview->forecast->recipients)->toBe($sent)
            ->and($campaign->fresh())->recipient_count->toBe($sent)->waiting_count->toBe($preview->waiting)
            ->and($preview->waiting > 0)->toBe($holdBack !== null)
            ->and($messages->pluck('tier')->filter()->count())->toBe($sent)
            ->and($messages)->toHaveCount($sent)
            ->and($preview->forecast->expected)->toBe(round($messages->sum('bounce_risk') / 10_000, 1))
            ->and($window['expected'])->toBe(round($stretch->sum('bounce_risk') / 10_000, 1))
            ->and($preview->forecast->onDeadDomains)->toBe($messages->whereNull('bounce_risk')->count())
            ->and($preview->forecast->unchecked)->toBe($messages->filter(fn (CampaignMessage $message): bool => Risk::named((string) $message->risk_group)['verdict'] === 'unchecked')->count())
            ->and($preview->forecast->domainsDue)->toBe(3)
            ->and(array_sum($preview->byVerdict))->toBe(150)
            ->and(min($preview->byVerdict))->toBe(0)
            ->and(count(array_filter($preview->byVerdict)))->toBe(5);

        // No other stretch of the campaign's own is nearer its limit.
        $chances = $messages->pluck('bounce_risk')->map(fn (?int $chance): int => $chance ?? 0)->all();
        $limits = StopLoss::thresholds();
        $nearest = 0.0;

        foreach (range(1, $sent) as $sent) {
            $size = StopLoss::window($sent, $limits);
            $nearest = max($nearest, array_sum(array_slice($chances, $sent - $size, $size)) / 10_000 / StopLoss::pausingBounces($sent, $limits));
        }

        expect($window['expected'] / $window['pauses_at'])->toBeGreaterThanOrEqual(round($nearest, 1) - 0.1);

        // The groups the freeze kept are the forecast's.
        $frozen = $messages->countBy('risk_group')->sortKeys()->all();
        $forecast = collect($groups)->mapWithKeys(fn (array $group): array => [$group['reason'] === null ? "{$group['provider']}:{$group['verdict']}" : "{$group['verdict']}:{$group['reason']}" => $group['people']])->sortKeys()->all();

        // The forecast's groups are the people sent, whom a hold back leaves
        // waiting aside.
        expect($frozen)->toBe($forecast)->and(count($frozen))->toBeGreaterThan($holdBack === null ? 12 : 4);
    })->with('databases')->with([
        'the verified order' => [SendOrder::Verified, null],
        'the verified order, holding back' => [SendOrder::Verified, 1.5],
        'the engagement order' => [SendOrder::Engagement, null],
    ]);

    it('plays each person\'s chance at the very place the freeze gives them', function (): void {
        $this->freezeTime();
        $list = CampaignList::factory()->create();
        // Google takes the business domain's mail, so its people share the
        // Gmail addresses' stream at twenty times their chance.
        Domain::factory()->create(['domain' => 'company.io', 'mail_provider' => 'gmail']);
        mt_srand(3);

        foreach (range(1, 50) as $i) {
            subscriberOn([$list], ['email' => "p{$i}@".(mt_rand(0, 2) ? 'gmail.com' : 'company.io')])->forceFill([
                'address_state' => 'pass', 'address_reasons' => [], 'address_checked_at' => now(),
                'proven_at' => now()->subDays(3), 'proven_by' => 'delivered',
            ])->save();
        }

        $campaign = Campaign::factory()->create(['target_lists' => [$list->id], 'send_order' => SendOrder::Verified]);
        Revision::factory()->of($campaign)->withContent()->create();
        $played = (new ReflectionMethod(Forecaster::class, 'inOrder'))->invoke(CampaignAudience::for($campaign)->forecaster(), [], []);

        app(StartCampaignAction::class)->execute($campaign, 50);
        $messages = CampaignMessage::query()->orderBy('position')->get();

        expect($messages->pluck('bounce_risk')->all())->toBe($played)
            ->and(array_count_values($played))->toHaveCount(2)
            // Not simply by id, where a forecast and a freeze that both left
            // the places out would agree too.
            ->and($messages->sortBy('subscriber_id')->pluck('bounce_risk')->all())->not->toBe($played);
    });

    it('tells the groups of whom a hold back leaves waiting as the freeze leaves them', function (): void {
        $this->freezeTime();
        $list = CampaignList::factory()->create();

        // One stream, its chance the same, half of it read by no check.
        foreach (range(1, 40) as $i) {
            subscriberOn([$list], ['email' => "p{$i}@gmail.com"])->forceFill($i > 20 ? [] : ['address_state' => 'pass', 'address_reasons' => [], 'address_checked_at' => now()])->save();
        }

        $campaign = Campaign::factory()->create(['target_lists' => [$list->id], 'send_order' => SendOrder::Verified, 'order_settings' => ['hold_back' => 0.42]]);
        Revision::factory()->of($campaign)->withContent()->create();
        $forecaster = CampaignAudience::for($campaign)->forecaster();
        $forecaster->forecast();
        $sent = array_filter($forecaster->byVerdict(sent: true));

        app(StartCampaignAction::class)->execute($campaign, 40);

        expect($sent)->toHaveCount(2)
            ->and(array_sum($sent))->toBe(15)
            ->and(CampaignMessage::query()->pluck('risk_group')->countBy(fn (string $group): string => explode(':', $group)[1])->sortKeys()->all())->toBe(collect($sent)->sortKeys()->all());
    });

    it('forecasts at the pace its sending domain\'s cap leaves', function (): void {
        $list = CampaignList::factory()->create();
        subscriberOn([$list]);
        subscriberOn([$list]);
        subscriberOn([$list]);
        $campaign = Campaign::factory()->create(['target_lists' => [$list->id], 'from_email' => 'news@news.example.com', 'pace' => ['first_day' => 100]]);
        $capped = Campaign::factory()->create(['target_lists' => [$list->id], 'from_email' => 'news@news.example.com', 'pace' => ['first_day' => 100, 'daily_cap' => 1]]);
        $days = fn (Campaign|array $of): ?int => ($of instanceof Campaign ? CampaignAudience::for($of) : new CampaignAudience($of, AudienceDefinition::fromStored(null)))->preview()->forecast?->days;

        expect($days($campaign))->toBe(1)->and($days($capped))->toBe(3);

        config()->set('campaigns.domain_daily_caps', ['news.example.com' => 2, 'elsewhere.com' => 1]);

        expect($days($campaign))->toBe(2)
            // A lower cap of its own stays, and lists without a campaign go
            // by the app's domain.
            ->and($days($capped))->toBe(3)
            ->and($days([$list->id]))->toBe(2);

        // No sender set up: no domain, and still a preview.
        config()->set('campaigns.mail.from', ['address' => null, 'name' => null]);
        config()->set('mail.from', ['address' => null, 'name' => null]);
        expect($days([$list->id]))->toBe(1);
    });

    it('has no forecast for a campaign that has started', function (): void {
        $list = CampaignList::factory()->create();
        subscriberOn([$list]);
        $campaign = Campaign::factory()->sending()->create(['target_lists' => [$list->id]]);

        expect(CampaignAudience::for($campaign)->preview())->forecast->toBeNull()->recipients->toBe(1)->byVerdict->toMatchArray(['unchecked' => 1])
            ->and(CampaignAudience::for($campaign)->hasStarted())->toBeTrue();
    });

    it('stops reading once its time is up', function (): void {
        $list = CampaignList::factory()->create();
        subscriberOn([$list]);

        expect((new CampaignAudience([$list->id], AudienceDefinition::fromStored(null)))->forecaster(0))->toBeNull()
            ->and((new CampaignAudience([$list->id], AudienceDefinition::fromStored(null)))->forecaster(60)?->forecast()->recipients)->toBe(1);
    });

    it('previews, forecasts and freezes as before in an app that hasn\'t run the 1.1 migration', function (string $driver): void {
        useDatabase($driver);
        $list = CampaignList::factory()->create();

        foreach (['mia@yahoo.com', 'sam@gmail.com', 'jd@gmail.com'] as $email) {
            subscriberOn([$list], ['email' => $email]);
        }

        $campaign = Campaign::factory()->create(['target_lists' => [$list->id]]);
        Revision::factory()->of($campaign)->withContent()->create();
        withoutAddressStub();
        $preview = CampaignAudience::for($campaign)->preview();

        expect($preview)->recipients->toBe(3)->byVerdict->toMatchArray(['unchecked' => 3])
            ->and($preview->forecast)->expected->toBe(0.2)->unchecked->toBe(3)->domainsDue->toBe(0)->pauseChance->toBe(0);

        app(StartCampaignAction::class)->execute($campaign, 3);

        expect($campaign->refresh()->status)->toBe(CampaignStatus::Sending)
            ->and(CampaignMessage::query()->count())->toBe(3)
            ->and(CampaignReport::build($campaign)['bounces_by_group'])->toBeNull();
    })->with('databases');

    it('counts languages as written, as the report does, whatever the database\'s collation', function (string $driver): void {
        useDatabase($driver);
        $list = CampaignList::factory()->create();
        subscriberOn([$list], ['locale' => 'pt_BR']);
        subscriberOn([$list], ['locale' => 'pt_br']);

        // MySQL's case-insensitive collation would merge them in a GROUP BY.
        expect((new CampaignAudience([$list->id], AudienceDefinition::fromStored(null)))->preview()->byLocale)->toBe(['pt_BR' => 1, 'pt_br' => 1]);
    })->with('databases');

    it('narrows the lists by every part of the audience, given together', function (): void {
        config()->set('campaigns.audiences', ['in-country' => MembersInCountry::class]);
        $news = CampaignList::factory()->create();

        // A member's subscriber, also on the news list, with a plan.
        $make = function (string $country, string $plan) use ($news): Subscriber {
            $member = Member::query()->create(['email' => fake()->unique()->safeEmail(), 'country' => $country]);
            $subscriber = Subscriber::findFor($member);
            $subscriber->forceFill(['custom_fields' => ['plan' => $plan]])->save();
            Subscription::factory()->for($news, 'list')->for($subscriber)->create();

            return $subscriber;
        };

        // Each of the others fails exactly one part.
        $match = $make('FR', 'pro');
        $otherCountry = $make('DE', 'pro');
        $otherPlan = $make('FR', 'free');
        $withLocale = $make('FR', 'pro');
        $withLocale->forceFill(['locale' => 'en'])->save();
        $notARecord = $make('FR', 'pro');
        $notASubscriber = $make('FR', 'pro');
        SavedAudience::factory()->create(['key' => 'pros', 'filters' => ['custom_fields' => ['plan' => 'pro']]]);
        $records = collect([$match, $otherCountry, $otherPlan, $withLocale, $notASubscriber])->pluck('subscribable_id')->all();

        $definition = AudienceDefinition::fromArray([
            'audience' => ['name' => 'in-country', 'parameters' => ['country' => 'FR']],
            'saved_audience' => 'pros',
            'filters' => ['locales' => [null]],
            'records' => ['members' => [...$records, 999]],
            'subscribers' => collect([$match, $otherCountry, $otherPlan, $withLocale, $notARecord])->pluck('id')->all(),
        ]);

        $named = fn (array $given): array => (new CampaignAudience([$news->id], AudienceDefinition::fromArray($given)))->recipients()->orderBy('id')->pluck('id')->all();

        expect((new CampaignAudience([$news->id], $definition))->recipients()->pluck('id')->all())->toBe([$match->id])
            ->and($named(['subscribers' => [$match->id], 'emails' => [$otherPlan->email]]))->toBe([$match->id, $otherPlan->id])
            ->and($named(['emails' => ['nobody@example.com']]))->toBe([])
            ->and($named(['subscribers' => []]))->toBe([])
            ->and(fn () => (new CampaignAudience([], $definition))->targeted())
            ->toThrow(CampaignsException::class, 'The campaign has no target lists');
    });

    it('targets what people did with an earlier campaign', function (string $driver): void {
        useDatabase($driver);
        $list = CampaignList::factory()->create();
        $earlier = Campaign::factory()->create(['key' => 'earlier']);
        $people = [];

        foreach (['clicked' => MessageStatus::Delivered, 'opened' => MessageStatus::Delivered, 'ignored' => MessageStatus::Sent, 'bounced' => MessageStatus::Failed, 'never' => null] as $name => $status) {
            $people[$name] = subscriberOn([$list], ['email' => "{$name}@example.com"]);

            if ($status !== null) {
                CampaignMessage::factory()->for($earlier)->for($people[$name])->create([
                    'status' => $status,
                    'opened_at' => in_array($name, ['clicked', 'opened'], true) ? now() : null,
                    'clicked_at' => $name === 'clicked' ? now() : null,
                ]);
            }
        }

        $who = fn (string $outcome): array => SubscriberFilters::fromArray(['campaigns' => [['campaign' => 'earlier', 'outcome' => $outcome]]])
            ->apply(Subscriber::query())
            ->orderBy('email')
            ->pluck('email')
            ->map(fn (string $email): string => strstr($email, '@', true))
            ->all();

        expect($who('received'))->toBe(['clicked', 'ignored', 'opened'])
            ->and($who('not_received'))->toBe(['bounced', 'never'])
            ->and($who('opened'))->toBe(['clicked', 'opened'])
            ->and($who('not_opened'))->toBe(['ignored'])
            ->and($who('clicked'))->toBe(['clicked'])
            ->and($who('not_clicked'))->toBe(['ignored', 'opened'])
            ->and(SubscriberFilters::fromArray(['campaigns' => [['campaign' => 'earlier', 'outcome' => 'opened']]])->toArray())
            ->toBe(['campaigns' => [['campaign' => 'earlier', 'outcome' => 'opened']]]);
    })->with('databases');
});
