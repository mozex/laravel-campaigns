<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Mozex\Campaigns\Actions\CreateCampaignAction;
use Mozex\Campaigns\Actions\DuplicateCampaignAction;
use Mozex\Campaigns\Actions\FreezeCampaignAction;
use Mozex\Campaigns\Actions\StartCampaignAction;
use Mozex\Campaigns\Actions\UpdateCampaignAction;
use Mozex\Campaigns\Actions\UpdateSettingsAction;
use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\Addresses\Risks;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\ContentRules;
use Mozex\Campaigns\Content\EmailSource;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Reports\CampaignProgress;
use Mozex\Campaigns\Reports\CampaignReport;
use Mozex\Campaigns\Sending\OrderPlan;

beforeEach(function (): void {
    sendFromExample();
    config()->set('app.url', 'https://www.example.com');
});

/**
 * A draft campaign to the "readers" list made through the action, as an
 * agent makes one.
 *
 * @param  array<string, mixed>  $settings
 */
function orderedCampaign(array $settings = [], string $key = 'news'): Campaign
{
    CampaignList::query()->where('key', 'readers')->first() ?? CampaignList::factory()->create(['key' => 'readers']);

    return app(CreateCampaignAction::class)->execute($key, 'News', EmailSource::contents([campaignEmail()]), ['lists' => ['readers'], ...$settings])->campaign;
}

/**
 * Someone on the readers list whose address a check read, with these facts.
 *
 * @param  array<string, mixed>  $facts
 */
function reader(string $email, array $facts = []): Subscriber
{
    $person = subscriberOn([CampaignList::query()->where('key', 'readers')->sole()], ['email' => $email]);
    $person->forceFill(['address_checked_at' => now(), 'address_state' => 'pass', 'address_reasons' => [], ...$facts])->save();

    return $person;
}

describe('the order a campaign takes', function (): void {
    it('copies the stored order and its settings when it is made, the given winning', function (): void {
        app(UpdateSettingsAction::class)->execute(['send_order.hold_back' => ['value' => 4.5, 'current' => null]]);

        $plain = orderedCampaign();
        $own = orderedCampaign(['send_order' => 'engagement', 'order_settings' => ['risk_budget' => 0.3]], 'own');

        expect($plain)->send_order->toBe(SendOrder::Verified)->order_settings->toBe(['risk_budget' => 0.5, 'hold_back' => 4.5, 'hold_groups' => true])
            ->and($own)->send_order->toBe(SendOrder::Engagement)->order_settings->toBe(['risk_budget' => 0.3, 'hold_back' => 4.5, 'hold_groups' => true]);

        // A later change of the defaults moves no campaign already made.
        app(UpdateSettingsAction::class)->execute(['send_order.default' => ['value' => 'engagement', 'current' => 'verified']]);

        expect($plain->fresh()->send_order)->toBe(SendOrder::Verified)
            ->and(orderedCampaign(key: 'later')->send_order)->toBe(SendOrder::Engagement);
    });

    it('changes while a draft, its settings merging into what it has', function (): void {
        $campaign = app(UpdateCampaignAction::class)->execute(orderedCampaign(), ['send_order' => 'engagement', 'order_settings' => ['hold_back' => 2, 'hold_groups' => false]]);

        expect($campaign)->send_order->toBe(SendOrder::Engagement)->order_settings->toBe(['risk_budget' => 0.5, 'hold_back' => 2, 'hold_groups' => false]);

        expect(fn () => app(UpdateCampaignAction::class)->execute($campaign, ['send_order' => 'fastest']))->toThrow(CampaignsException::class, '"verified" or "engagement"')
            ->and(fn () => app(UpdateCampaignAction::class)->execute($campaign, ['order_settings' => ['risk_budget' => 0]]))->toThrow(CampaignsException::class, 'above 0, up to 1')
            ->and(fn () => app(UpdateCampaignAction::class)->execute($campaign, ['order_settings' => ['hold_back' => -1]]))->toThrow(CampaignsException::class, 'from 0 to 1,000,000')
            ->and(fn () => app(UpdateCampaignAction::class)->execute($campaign, ['order_settings' => ['hold_groups' => 'yes']]))->toThrow(CampaignsException::class, 'hold_groups is true or false')
            ->and(fn () => app(UpdateCampaignAction::class)->execute($campaign, ['order_settings' => ['spread' => true]]))->toThrow(CampaignsException::class, 'use risk_budget, hold_back, hold_groups');
    });

    it('is copied by a duplicate as the original holds it, none for one made before 1.2', function (): void {
        $original = app(UpdateCampaignAction::class)->execute(orderedCampaign(), ['order_settings' => ['hold_back' => 1]]);
        $old = Campaign::factory()->create(['send_order' => null, 'order_settings' => null]);
        Revision::factory()->of($old)->withContent()->create();

        expect(app(DuplicateCampaignAction::class)->execute($original, 'copy', 'Copy'))
            ->send_order->toBe(SendOrder::Verified)->order_settings->toBe(['risk_budget' => 0.5, 'hold_back' => 1, 'hold_groups' => true])
            ->and(app(DuplicateCampaignAction::class)->execute($old, 'old-copy', 'Old copy'))
            ->send_order->toBeNull()->order_settings->toBeNull();
    });

    it('takes the engagement order and no settings in an app that hasn\'t run the 1.2 migration', function (): void {
        withoutOrderStub();
        $campaign = orderedCampaign();

        expect(array_key_exists('send_order', $campaign->getAttributes()))->toBeFalse()
            ->and(CampaignAudience::for($campaign)->order()[0])->toBe(SendOrder::Engagement)
            ->and(fn () => app(UpdateCampaignAction::class)->execute($campaign, ['send_order' => 'verified']))->toThrow(CampaignsException::class, '1.2 migration');

        subscriberOn([CampaignList::query()->where('key', 'readers')->sole()], ['email' => 'ann@gmail.com', 'last_clicked_at' => now()->subDays(3)]);
        app(StartCampaignAction::class)->execute($campaign, 1);

        expect($campaign->fresh()->status)->toBe(CampaignStatus::Sending)
            ->and(CampaignMessage::query()->sole()->position)->toBe(0)
            ->and(CampaignReport::for($campaign->fresh())['by_tier']['engaged']['messages'])->toBe(1);
    });
});

describe('freezing in the verified order', function (): void {
    it('sends the proven first, the first day to the safe alone, and the rest spread through the remainder', function (string $driver): void {
        useDatabase($driver);
        $this->freezeTime();
        config()->set('campaigns.pace.first_day', 4);
        $campaign = orderedCampaign();

        // In no order: the rest first by id, the proven last.
        foreach (range(1, 4) as $i) {
            reader("rest{$i}@company.io");
        }

        foreach (range(1, 6) as $i) {
            reader("proven{$i}@gmail.com", ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);
        }

        reader('likely@yahoo.com', ['real_person_at' => now()->subDays(3)]);

        app(StartCampaignAction::class)->execute($campaign, 11);
        $sent = CampaignMessage::query()->orderBy('position')->get();
        $order = $sent->pluck('email')->all();

        expect($campaign->fresh())->recipient_count->toBe(11)->waiting_count->toBe(0)
            ->and(array_slice($order, 0, 4))->each->toStartWith('proven')
            ->and($sent->pluck('position')->all())->toBe(range(0, 10))
            ->and($sent->pluck('tier')->unique()->all())->toBe([EngagementTier::Silent])
            // The rest is spread among the three safe left, never last.
            ->and(array_keys(array_filter($order, fn (string $email): bool => str_starts_with($email, 'rest'))))->toBe([4, 6, 8, 10])
            ->and(array_search('likely@yahoo.com', $order, true))->toBeGreaterThan(array_search('proven6@gmail.com', $order, true));
    })->with('databases');

    it('holds back the rest beyond hold_back, lowest chance first, and says how many wait', function (string $driver): void {
        useDatabase($driver);
        $this->freezeTime();
        $campaign = orderedCampaign(['order_settings' => ['hold_back' => 0.2]]);
        Domain::factory()->create(['domain' => 'yahoo.com', 'provider' => 'yahoo']);
        Domain::factory()->create(['domain' => 'gmail.com', 'provider' => 'gmail']);

        foreach (range(1, 5) as $i) {
            reader("unknown{$i}@gmail.com", ['domain' => 'gmail.com']);
            reader("unknown{$i}@yahoo.com", ['domain' => 'yahoo.com']);
        }

        reader('proven@gmail.com', ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);
        $preview = CampaignAudience::for($campaign)->preview();

        // Gmail's 2.8% go first, all five within 0.2; none of Yahoo's 11.7%.
        expect($preview)->recipients->toBe(11)->waiting->toBe(5)
            ->and($preview->forecast)->recipients->toBe(6)->waiting->toBe(5);

        app(StartCampaignAction::class)->execute($campaign, 11);

        expect($campaign->fresh())->status->toBe(CampaignStatus::Sending)->recipient_count->toBe(6)->waiting_count->toBe(5)
            ->and(CampaignMessage::query()->pluck('email')->sort()->values()->all())->toBe([
                'proven@gmail.com', 'unknown1@gmail.com', 'unknown2@gmail.com', 'unknown3@gmail.com', 'unknown4@gmail.com', 'unknown5@gmail.com',
            ])
            ->and(CampaignProgress::of($campaign->fresh()))->waiting_count->toBe(5)
            ->send_order->toContain('5 held back for a later campaign');
    })->with('databases');

    it('writes whoever moved between its two reads, after the last place', function (): void {
        $this->freezeTime();
        $campaign = orderedCampaign();
        $moving = reader('moving@company.io');

        foreach (range(1, 3) as $i) {
            reader("proven{$i}@gmail.com", ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);
        }

        // Proven between the plan and the writing: the plan counted them
        // in the rest.
        app()->bind(FreezeCampaignAction::class, fn () => new class(app(ContentRules::class), $moving) extends FreezeCampaignAction
        {
            public function __construct(ContentRules $rules, protected Subscriber $moving)
            {
                parent::__construct($rules);
            }

            protected function plan(Campaign $campaign, int $expected, ?BounceRates $rates): ?array
            {
                $plan = parent::plan($campaign, $expected, $rates);
                $this->moving->forceFill(['proven_at' => now()->subDay(), 'proven_by' => 'delivered'])->save();

                return $plan;
            }
        });

        app(StartCampaignAction::class)->execute($campaign, 4);
        $positions = CampaignMessage::query()->orderBy('position')->pluck('position', 'email')->all();

        expect($campaign->fresh()->status)->toBe(CampaignStatus::Sending)
            ->and($positions)->toHaveCount(4)
            ->and(array_unique($positions))->toHaveCount(4)
            ->and(array_key_last($positions))->toBe('moving@company.io');
    });

    it('writes whoever moved into a stream it had counted, and nobody in another\'s place', function (?float $holdBack, int $sent): void {
        $this->freezeTime();
        $campaign = orderedCampaign(['order_settings' => ['hold_back' => $holdBack]]);
        // The lowest id, so everyone of the stream it moves into comes a
        // rank later than the plan counted them.
        $moving = reader('moving@gmail.com', ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);

        foreach (range(1, 10) as $i) {
            reader("unknown{$i}@gmail.com");
        }

        app()->bind(FreezeCampaignAction::class, fn () => new class(app(ContentRules::class), $moving) extends FreezeCampaignAction
        {
            public function __construct(ContentRules $rules, protected Subscriber $moving)
            {
                parent::__construct($rules);
            }

            protected function plan(Campaign $campaign, int $expected, ?BounceRates $rates): ?array
            {
                $plan = parent::plan($campaign, $expected, $rates);
                $this->moving->forceFill(['proven_at' => null, 'proven_by' => null])->save();

                return $plan;
            }
        });

        app(StartCampaignAction::class)->execute($campaign, 11);
        $positions = CampaignMessage::query()->orderBy('position')->pluck('position', 'email')->all();

        expect($campaign->fresh())->status->toBe(CampaignStatus::Sending)->recipient_count->toBe($sent)->waiting_count->toBe(11 - $sent)
            ->and($positions)->toHaveCount($sent)
            ->and(array_unique($positions))->toHaveCount($sent);

        // The last by id has no place left: after everyone, or waiting.
        $holdBack === null
            ? expect(array_key_last($positions))->toBe('unknown10@gmail.com')
            : expect($positions)->not->toHaveKey('unknown10@gmail.com');
    })->with([
        'everyone goes' => [null, 11],
        // 0.14 expected bounces at 2.8% each.
        'five of the stream go' => [0.14, 5],
    ]);

    it('spreads people added together over the campaign, whom a hold back takes too', function (?float $holdBack, int $sent): void {
        $this->freezeTime();
        $campaign = orderedCampaign(['order_settings' => ['hold_back' => $holdBack]]);

        foreach (range(1, 40) as $i) {
            reader(($i > 30 ? 'imported' : 'joined')."{$i}@gmail.com");
        }

        app(StartCampaignAction::class)->execute($campaign, 40);
        $emails = CampaignMessage::query()->orderBy('position')->pluck('email');
        $imported = $emails->chunk((int) ceil($sent / 2))->map(fn (Collection $half): int => $half->filter(fn (string $email): bool => str_starts_with($email, 'imported'))->count())->all();

        // The last ten ids, a quarter of everyone: a quarter of each half.
        expect($emails)->toHaveCount($sent)
            ->and($imported)->toHaveCount(2)->each->toBeGreaterThanOrEqual((int) floor($sent / 8))->toBeLessThanOrEqual((int) ceil($sent / 8) + 1);
    })->with([
        'everyone goes' => [null, 40],
        // 0.56 expected bounces at 2.8% each.
        'half of them go' => [0.56, 20],
    ]);

    it('leaves waiting whoever moved into the rest between its two reads while it holds people back', function (): void {
        $this->freezeTime();
        $campaign = orderedCampaign(['order_settings' => ['hold_back' => 0.1]]);
        $moving = reader('moving@company.io', ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);
        reader('proven@gmail.com', ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);

        // Its proof cleared between the plan and the writing: the plan
        // counted them among the proven, and no one of the rest was planned.
        app()->bind(FreezeCampaignAction::class, fn () => new class(app(ContentRules::class), $moving) extends FreezeCampaignAction
        {
            public function __construct(ContentRules $rules, protected Subscriber $moving)
            {
                parent::__construct($rules);
            }

            protected function plan(Campaign $campaign, int $expected, ?BounceRates $rates): ?array
            {
                $plan = parent::plan($campaign, $expected, $rates);
                $this->moving->forceFill(['proven_at' => null, 'proven_by' => null])->save();

                return $plan;
            }
        });

        app(StartCampaignAction::class)->execute($campaign, 2);

        expect($campaign->fresh())->status->toBe(CampaignStatus::Sending)->recipient_count->toBe(1)->waiting_count->toBe(1)
            ->and(CampaignMessage::query()->pluck('email')->all())->toBe(['proven@gmail.com']);
    });

    it('keeps the engagement order for a campaign made before 1.2, its tier on each email', function (string $driver): void {
        useDatabase($driver);
        $this->freezeTime();
        $campaign = orderedCampaign();
        $campaign->forceFill(['send_order' => null, 'order_settings' => null])->save();
        reader('silent@gmail.com', ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);
        reader('engaged@company.io')->forceFill(['last_clicked_at' => now()->subDays(3)])->save();

        app(StartCampaignAction::class)->execute($campaign, 2);
        $sent = CampaignMessage::query()->orderBy('position')->get();

        expect($sent->pluck('email')->all())->toBe(['engaged@company.io', 'silent@gmail.com'])
            ->and($sent->pluck('tier')->all())->toBe([EngagementTier::Engaged, EngagementTier::Silent])
            ->and($sent->last()->position)->toBeGreaterThanOrEqual(2 * FreezeCampaignAction::TIER_STEP)
            ->and($campaign->fresh()->waiting_count)->toBe(0)
            ->and(CampaignProgress::of($campaign->fresh())['send_order'])->toStartWith('Engagement');
    })->with('databases');

    it('reports each email by the tier it kept, whatever its place', function (): void {
        $this->freezeTime();
        $campaign = orderedCampaign();
        reader('engaged@company.io')->forceFill(['last_clicked_at' => now()->subDays(3)])->save();
        reader('silent@gmail.com');

        app(StartCampaignAction::class)->execute($campaign, 2);

        expect(CampaignMessage::query()->max('position'))->toBe(1)
            ->and(collect(CampaignReport::for($campaign->fresh())['by_tier'])->map(fn (array $row): int => $row['messages'])->all())
            ->toMatchArray(['engaged' => 1, 'active' => 0, 'silent' => 1]);
    });
});

it('places people by the stream the forecast gives them', function (): void {
    $risks = new Risks(new BounceRates);
    $row = (object) ['email' => 'ann@company.io'];

    expect(OrderPlan::stream(EngagementTier::Active, $risks->of($row), $risks->turn($row, $risks->of($row))))->toStartWith('r4');
});
