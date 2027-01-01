<?php

declare(strict_types=1);

use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\Addresses\Forecaster;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Reports\CheckSummary;
use Mozex\Campaigns\Sending\Pace;
use Mozex\Campaigns\Sending\StopLoss;

/**
 * An empty forecaster by the default limits and pace, or with some replaced.
 *
 * @param  array<string, int|float>  $limits
 * @param  array<string, mixed>  $pace
 * @param  ?array<string, int|float>  $domain  the domain's limits, when not the campaign's
 */
function forecaster(array $limits = [], array $pace = [], ?array $domain = null, bool $heard = true, ?BounceRates $rates = null, SendOrder $order = SendOrder::Engagement, ?float $holdBack = null): Forecaster
{
    $campaign = (new Campaign)->forceFill(['status' => CampaignStatus::Draft, 'pace' => $pace]);

    return new Forecaster(
        $rates ?? new BounceRates,
        [...StopLoss::thresholds(), ...$limits],
        [...StopLoss::thresholds(), ...$domain ?? $limits],
        Pace::resolve($campaign),
        $heard,
        $order,
        0.5,
        $holdBack,
    );
}

/**
 * So many people who share a risk.
 */
function people(Forecaster $forecaster, int $count, Risk $risk, EngagementTier $tier = EngagementTier::Silent): Forecaster
{
    for ($i = 0; $i < $count; $i++) {
        $forecaster->add($tier, $risk);
    }

    return $forecaster;
}

/**
 * A risk of this many hundredths of a percent.
 */
function chanceOf(int $chance, AddressVerdict $verdict = AddressVerdict::Unknown, MailboxProvider $provider = MailboxProvider::Other): Risk
{
    return new Risk($provider, $verdict, null, $chance);
}

/** Limits no campaign reaches, to hold one of the two rules apart. */
const NO_LIMITS = ['early_hard_bounces' => 1_000_000, 'early_hard_bounce_rate' => 100, 'hard_bounce_rate' => 100];

/**
 * How often a campaign pauses, in percent, by the stop-loss's rules as its
 * docblock states them, counted again from the sends at every bounce.
 * Written apart from the forecaster on purpose, email by email.
 *
 * @param  list<int>  $order  chances in hundredths of a percent
 * @param  list<int>  $days  how many each day sends
 */
function playedOut(array $order, array $days, int $runs): float
{
    $limits = StopLoss::thresholds();
    $pauses = 0;
    mt_srand(20261215);

    $trips = function (array $bounces, int $first, int $last) use ($limits): bool {
        $sends = $last - $first + 1;
        $among = fn (int $from): int => count(array_filter($bounces, fn (int $bounce): bool => $bounce >= $from));

        if ($sends < $limits['early_until']) {
            return $among($first) >= $limits['early_hard_bounces']
                || ($sends >= $limits['early_min_sends'] && $among($first) * 100 / $sends >= $limits['early_hard_bounce_rate']);
        }

        $window = min($sends, $limits['hard_bounce_window']);

        return $among($last - $window + 1) * 100 / $window > $limits['hard_bounce_rate'];
    };

    for ($run = 0; $run < $runs; $run++) {
        $bounces = [];
        $day = $sentToday = $before = 0;

        foreach ($order as $i => $chance) {
            if ($sentToday === $days[$day]) {
                $before = $days[$day++];
                $sentToday = 0;
            }

            $sentToday++;

            if (mt_rand(1, 10_000) > $chance) {
                continue;
            }

            $bounces[] = $i + 1;
            $recent = array_slice($bounces, -60);

            // Its own sends, then its domain's last 24 hours.
            if ($trips($recent, 1, $i + 1) || $trips($recent, $i + 2 - max($sentToday, $before), $i + 1)) {
                $pauses++;

                break;
            }
        }
    }

    return 100 * $pauses / $runs;
}

it('expects the chances added up, within the range of every group\'s rate', function (): void {
    $forecaster = forecaster();
    $rates = new BounceRates;
    people($forecaster, 100, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Unknown));
    people($forecaster, 50, $rates->risk(MailboxProvider::Yahoo, AddressVerdict::Risky, ['gibberish']));
    people($forecaster, 10, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Risky, ['gibberish']));
    people($forecaster, 20, $rates->risk(MailboxProvider::Other, AddressVerdict::Risky, noMail: 'dead_once'));
    $forecaster->domainsDue(3);

    // 2.8 and 25.2; 1.423% to 5.438% of 100, 36.4% to 47.8% of 60.
    expect($forecaster->forecast())
        ->recipients->toBe(180)
        ->expected->toBe(28.0)
        ->low->toBe(23.3)
        ->high->toBe(34.1)
        ->ownEmails->toBe(0)
        ->onDeadDomains->toBe(20)
        ->domainsDue->toBe(3)
        ->unchecked->toBe(0)
        ->and($forecaster->byVerdict())->toBe(['proven' => 0, 'likely' => 0, 'unknown' => 100, 'risky' => 80, 'undeliverable' => 0, 'unchecked' => 0])
        // A reason's group holds every provider's people.
        ->and($forecaster->groups())->toBe([
            ['provider' => null, 'verdict' => 'risky', 'reason' => 'gibberish', 'people' => 60, 'expected_hard_bounces' => 25.2, 'rate' => 42.0, 'rate_low' => 36.4, 'rate_high' => 47.81, 'own_emails' => 0],
            ['provider' => 'gmail', 'verdict' => 'unknown', 'reason' => null, 'people' => 100, 'expected_hard_bounces' => 2.8, 'rate' => 2.8, 'rate_low' => 1.42, 'rate_high' => 5.44, 'own_emails' => 0],
            ['provider' => null, 'verdict' => 'risky', 'reason' => 'dead_once', 'people' => 20, 'expected_hard_bounces' => null, 'rate' => null, 'rate_low' => null, 'rate_high' => null, 'own_emails' => null],
        ]);
});

it('gives the chance the whole campaign pauses, not its worst stretch\'s', function (int $people, int $chance, array $days): void {
    $forecast = people(forecaster(), $people, chanceOf($chance))->forecast();

    // Both are samples: 3 points either way for each.
    expect($forecast->pauseChance)->toEqualWithDelta(playedOut(array_fill(0, $people, $chance), $days, 1500), 7);
})->with([
    'a thousand at 1.5%' => [1000, 150, [100, 120, 144, 172, 207, 248, 298]],
    'two thousand at 1%' => [2000, 100, [100, 120, 144, 172, 207, 248, 298, 358, 429]],
    'a small list' => [150, 300, [100, 120]],
    'fewer than a stop-loss judges' => [40, 800, [100]],
]);

it('gives the same people the same chance every time', function (): void {
    $chances = array_map(fn (): ?int => people(forecaster(), 2000, chanceOf(100))->forecast()->pauseChance, range(1, 3));

    expect(array_unique($chances))->toHaveCount(1)->and($chances[0])->toBeGreaterThan(40)->toBeLessThan(80);
});

it('holds the campaign\'s own limits and its domain\'s apart', function (): void {
    $chance = fn (array $campaign, array $domain): ?int => people(forecaster($campaign, domain: $domain), 2000, chanceOf(100))->forecast()->pauseChance;
    $both = $chance([], []);
    $domain = $chance(NO_LIMITS, []);
    $campaign = $chance([], NO_LIMITS);

    // At this pace a day sends fewer than the campaign's window holds, so
    // fewer bounces pass the domain's 2%.
    expect($domain)->toBeGreaterThan($campaign)
        ->and($both)->toBeGreaterThanOrEqual($domain)
        ->and($chance(NO_LIMITS, NO_LIMITS))->toBe(0);
});

it('names the stretch where the most is expected against what pauses it, and its day', function (): void {
    // Ten hopeless people in the middle of 1,000 fine ones.
    $forecaster = people(forecaster(domain: NO_LIMITS), 600, chanceOf(10));
    people($forecaster, 10, chanceOf(5000));
    people($forecaster, 390, chanceOf(10));

    expect($forecaster->forecast()->window)->toMatchArray(['emails' => 500, 'from' => 111, 'to' => 610, 'expected' => 5.5, 'pauses_at' => 11, 'day' => 5, 'limits' => 'campaign'])
        // The days send 100, 120, 144, 172, 207, 248 and 298.
        ->and($forecaster->forecast()->days)->toBe(7);

    // The same held to the domain's 24 hours: day 5 has sent 207 by its end,
    // the first day to hold the 200 its 2% counts from.
    $forecaster = people(forecaster(NO_LIMITS, domain: []), 600, chanceOf(10));
    people($forecaster, 10, chanceOf(5000));
    people($forecaster, 390, chanceOf(10));

    expect($forecaster->forecast()->window)->toMatchArray(['emails' => 207, 'from' => 537, 'to' => 743, 'pauses_at' => 5, 'day' => 5, 'limits' => 'domain']);
});

it('sends in the order the freeze gives: the tiers in turn, the providers in turn within each', function (): void {
    // Two engaged Yahoo people who will bounce, added last, go first, after
    // a Gmail one each.
    $forecaster = people(forecaster(), 300, chanceOf(0, provider: MailboxProvider::Gmail));
    people($forecaster, 2, chanceOf(0, provider: MailboxProvider::Gmail), EngagementTier::Engaged);
    people($forecaster, 2, chanceOf(10_000, provider: MailboxProvider::Yahoo), EngagementTier::Engaged);

    expect($forecaster->forecast()->window)->toMatchArray(['from' => 1, 'to' => 50, 'pauses_at' => 3, 'expected' => 2.0]);

    $forecaster = people(forecaster(['early_min_sends' => 1]), 300, chanceOf(0, provider: MailboxProvider::Gmail));
    people($forecaster, 2, chanceOf(0, provider: MailboxProvider::Gmail), EngagementTier::Engaged);
    people($forecaster, 2, chanceOf(10_000, provider: MailboxProvider::Yahoo), EngagementTier::Engaged);

    // Gmail, Yahoo, Gmail, Yahoo: one bounce pauses at any count, and the
    // second email brings it.
    expect($forecaster->forecast())->window->toMatchArray(['to' => 4, 'expected' => 2.0, 'pauses_at' => 1])->pauseChance->toBe(100);
});

it('can\'t tell while only people no check has read would pause it', function (): void {
    $unread = chanceOf(800, AddressVerdict::Unchecked);
    $forecast = people(people(forecaster(), 1000, chanceOf(50)), 500, $unread)->forecast();

    expect($forecast)->pauseChance->toBeNull()->isLikelyToPause()->toBeNull()->mayPause()->toBeNull()->unchecked->toBe(500)
        ->warning->toContain('can\'t be told', '500 of its 1,500 people', 'check_addresses');

    // Others would pause it without them, or too few would to matter.
    expect(people(people(forecaster(), 1000, chanceOf(400)), 500, $unread)->forecast())->isLikelyToPause()->toBeTrue()->warning->toContain('likely to pause it')
        ->and(people(people(forecaster(), 1000, chanceOf(10)), 20, $unread)->forecast())->mayPause()->toBeFalse()->warning->toBeNull();
});

it('can\'t tell while the driver hears nothing back', function (): void {
    expect(people(forecaster(heard: false), 1000, chanceOf(400))->forecast())
        ->pauseChance->toBeNull()
        ->expected->toBe(40.0)
        ->warning->toContain('may pass the limits', 'driver hears of few bounces')
        ->and(people(forecaster(heard: false), 1000, chanceOf(10))->forecast())->pauseChance->toBeNull()->warning->toBeNull();
});

it('gives no chance in its advice either where nobody can tell', function (): void {
    $rates = new BounceRates;
    $mixed = fn (bool $heard): Forecaster => people(people(people(forecaster(heard: $heard), 1000, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven)), 60, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Undeliverable)), 500, $rates->risk(MailboxProvider::Yahoo, AddressVerdict::Unchecked));

    expect(array_unique(array_column($mixed(false)->advice(), 'pause_chance')))->toBe([null]);

    // Without the undeliverable, only the unchecked would pause it; without
    // the unchecked, the undeliverable still would; without both, nobody.
    expect(array_map(fn (array $choice): array => [array_column($choice['leave_out'], 'verdict'), $choice['pause_chance'] === null ? null : $choice['pause_chance'] >= Forecaster::MAY], $mixed(true)->advice()))->toBe([
        [['undeliverable'], null],
        [['unchecked'], true],
        [['undeliverable', 'unchecked'], false],
    ]);
});

it('plays the campaign once for its forecast and its advice, and stops drawing in the end', function (): void {
    $counting = new class(new BounceRates, StopLoss::thresholds(), StopLoss::thresholds(), Pace::resolve((new Campaign)->forceFill(['status' => CampaignStatus::Draft]))) extends Forecaster
    {
        public int $whole = 0;

        protected const MOST_DRAWS = 1;

        protected function read(array $without = [], array $harmless = []): array
        {
            $this->whole += (int) ($without === [] && $harmless === []);

            return parent::read($without, $harmless);
        }
    };
    people($counting, 1000, chanceOf(150));

    // One run alone tells yes or no.
    expect($counting->forecast()->pauseChance)->toBeIn([0, 100]);
    $counting->advice();
    $counting->forecast();
    expect($counting->whole)->toBe(1);

    people($counting, 1, chanceOf(150));
    expect($counting->forecast()->recipients)->toBe(1001);
});

it('plays a campaign as often as its bounces allow, however sure some of them are', function (int $runs, array $order): void {
    expect((new ReflectionMethod(Forecaster::class, 'runs'))->invoke(forecaster(), $order))->toBe($runs);
})->with([
    'a small one' => [1000, array_fill(0, 2000, 100)],
    'with a hundred certain to bounce' => [1000, [...array_fill(0, 2000, 100), ...array_fill(0, 100, 10_000)]],
    'a large one' => [400, array_fill(0, 100_000, 100)],
    'a huge one' => [200, array_fill(0, 500_000, 100)],
]);

it('says what leaving each group out would change', function (): void {
    config(['campaigns.addresses.rates.proven' => 0.5]);
    $rates = new BounceRates;
    $forecaster = people(forecaster(), 900, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven), EngagementTier::Engaged);
    people($forecaster, 300, $rates->risk(MailboxProvider::Other, AddressVerdict::Risky, ['gibberish']), EngagementTier::Engaged);
    people($forecaster, 300, $rates->risk(MailboxProvider::Yahoo, AddressVerdict::Unknown));
    people($forecaster, 400, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Unknown));

    expect($forecaster->forecast())->isLikelyToPause()->toBeTrue();
    $advice = $forecaster->advice();

    expect(array_column($advice, 'leave_out'))->toBe([
        [['provider' => null, 'verdict' => 'risky']],
        [['provider' => 'yahoo', 'verdict' => 'unknown']],
        [['provider' => null, 'verdict' => 'risky'], ['provider' => 'yahoo', 'verdict' => 'unknown']],
    ])
        ->and(array_column($advice, 'people'))->toBe([300, 300, 600])
        ->and(array_column($advice, 'recipients'))->toBe([1600, 1600, 1300])
        ->and($advice[0]['expected_hard_bounces'])->toBe(50.8)
        ->and($advice[2]['expected_hard_bounces'])->toBe(15.7)
        ->and($advice[2]['pause_chance'])->toBeLessThan($advice[0]['pause_chance']);

    // Nothing to advise while it won't pause, or with nobody in it.
    expect(people(forecaster(), 900, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven))->advice())->toBe([])
        ->and(forecaster()->advice())->toBe([])
        ->and(forecaster()->forecast())->recipients->toBe(0)->expected->toBe(0.0)->pauseChance->toBe(0)->window->toBeNull()->days->toBe(0);
});

it('warns of the spam sign-ups and the block of never-mailed addresses an average hides', function (): void {
    // A list mailed for years. The most active on it are accounts made by
    // machines, and a block nobody ever mailed came in together.
    $rates = new BounceRates;
    $list = function () use ($rates): Forecaster {
        $forecaster = people(forecaster(), 4300, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven), EngagementTier::Active);
        people($forecaster, 400, $rates->risk(MailboxProvider::Yahoo, AddressVerdict::Unknown));

        return people($forecaster, 1500, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven));
    };

    $clean = $list()->forecast();
    $forecaster = $list();
    people($forecaster, 120, $rates->risk(MailboxProvider::Other, AddressVerdict::Risky, ['gibberish']), EngagementTier::Engaged);
    $spammed = $forecaster->forecast();

    // Under 2% over the whole campaign, and still a pause in its first days.
    expect($spammed->expected / $spammed->recipients)->toBeLessThan(0.02)
        ->and($spammed)->isLikelyToPause()->toBeTrue()
        ->and($spammed->window)->day->toBeLessThanOrEqual(3)
        ->and($clean)->isLikelyToPause()->toBeTrue()
        ->and($clean->window['day'])->toBeGreaterThan(9);
});

it('keeps that list under its limits in the verified order, holding back what the forecast names', function (): void {
    $rates = new BounceRates;
    $list = function (SendOrder $order, ?float $holdBack = null) use ($rates): Forecaster {
        $forecaster = people(forecaster(order: $order, holdBack: $holdBack), 4300, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven), EngagementTier::Active);
        people($forecaster, 400, $rates->risk(MailboxProvider::Yahoo, AddressVerdict::Unknown));
        people($forecaster, 1500, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven));

        return people($forecaster, 120, $rates->risk(MailboxProvider::Other, AddressVerdict::Risky, ['gibberish']), EngagementTier::Engaged);
    };

    $today = $list(SendOrder::Engagement)->forecast();
    $verified = $list(SendOrder::Verified)->forecast();
    preg_match('/all but about ([\d.]+) /', (string) $verified->warning, $named);
    $held = $list(SendOrder::Verified, (float) $named[1])->forecast();

    // Today's order sends the sign-ups first, ten times what pauses it in its
    // first days; the verified order spreads them, its worst stretch near
    // its limit days later, and the hold back the forecast names keeps
    // every stretch within half of it.
    expect($today)->isLikelyToPause()->toBeTrue()->fitsBudget->toBeNull()
        ->and($today->window['expected'])->toBeGreaterThan(5 * $today->window['pauses_at'])
        ->and($verified->window['expected'])->toBeLessThan($verified->window['pauses_at'] + 1)
        ->and($verified->window['day'])->toBeGreaterThan($today->window['day'])
        ->and($verified->fitsBudget)->toBeFalse()
        ->and($held)->fitsBudget->toBeTrue()->waiting->toBeGreaterThan(0)
        ->and($held->recipients + $held->waiting)->toBe(6320)
        ->and($held->window['expected'])->toBeLessThanOrEqual($held->window['pauses_at'] / 2)
        ->and($held->pauseChance)->toBeLessThan($verified->pauseChance);
});

it('names only a hold back that fits once it is set, and judges a stretch at the budget as fitting it', function (): void {
    $list = function (?float $holdBack = null, array $limits = []): Forecaster {
        $forecaster = people(forecaster($limits, order: SendOrder::Verified, holdBack: $holdBack), 3000, chanceOf(30, AddressVerdict::Proven, MailboxProvider::Gmail));

        foreach (range(1, 469) as $i) {
            $forecaster->add(EngagementTier::Silent, chanceOf(1500));
            $forecaster->add(EngagementTier::Silent, chanceOf(750, provider: MailboxProvider::Yahoo));
        }

        return $forecaster;
    };

    $warning = (string) $list()->forecast()->warning;
    preg_match('/all but about ([\d.]+) /', $warning, $named);

    expect($warning)->toContain('(hold_back)')
        ->and($list((float) $named[1])->forecast()->fitsBudget)->toBeTrue();

    // 4.2 expected where 6 pause it, at a budget of 0.7, is within it,
    // though 0.7 * 6 is 4.199999... as a float.
    $level = forecaster(order: SendOrder::Verified);
    $fits = new ReflectionMethod(Forecaster::class, 'fits');
    $budget = new ReflectionProperty(Forecaster::class, 'riskBudget');
    $budget->setValue($level, 0.7);

    expect($fits->invoke($level, 42_000, 6))->toBeTrue()->and($fits->invoke($level, 42_001, 6))->toBeFalse();
});

it('plays the verified order\'s places too where it leaves a group out or takes it for harmless', function (): void {
    // Three groups whose mail the same servers take, so one stream.
    $risks = [
        chanceOf(10, AddressVerdict::Proven, MailboxProvider::Gmail),
        chanceOf(200, AddressVerdict::Proven),
        chanceOf(50, AddressVerdict::Proven, MailboxProvider::Yahoo),
    ];
    mt_srand(11);
    $everyone = [0, 1, 2, ...array_map(fn (): int => mt_rand(0, 2), range(1, 57))];
    $order = function (array $people, array $without = [], array $harmless = []) use ($risks): array {
        $forecaster = forecaster(order: SendOrder::Verified);

        foreach ($people as $group) {
            $forecaster->add(EngagementTier::Silent, $risks[$group], MailboxProvider::Gmail);
        }

        return (new ReflectionMethod(Forecaster::class, 'inOrder'))->invoke($forecaster, $without, $harmless);
    };
    $others = array_values(array_filter($everyone, fn (int $group): bool => $group !== 1));

    // Harmless, they keep their places; left out, the others take theirs
    // as a campaign without them would give them.
    expect($order($everyone, harmless: [1 => true]))->toBe(array_map(fn (int $chance): int => $chance === 200 ? 0 : $chance, $order($everyone)))
        ->and($order($everyone, without: [1 => true]))->toBe($order($others))
        ->and($order($others))->not->toBe(array_map(fn (int $group): ?int => $risks[$group]->chance, $others));
});

it('tells of the people sent alone under a hold back, and of everyone again once somebody joins', function (): void {
    $rates = new BounceRates;
    $forecaster = people(forecaster(order: SendOrder::Verified, holdBack: 3), 4000, $rates->risk(MailboxProvider::Gmail, AddressVerdict::Proven));
    people($forecaster, 300, $rates->risk(MailboxProvider::Yahoo, AddressVerdict::Unknown));
    people($forecaster, 120, $rates->risk(MailboxProvider::Other, AddressVerdict::Risky, ['gibberish']), EngagementTier::Engaged);
    $forecast = $forecaster->forecast();

    // The risky all wait, so no choice is to leave them out.
    expect(array_sum($forecaster->byVerdict(sent: true)))->toBe($forecast->recipients)
        ->and(array_sum($forecaster->byVerdict()))->toBe($forecast->recipients + $forecast->waiting)
        ->and(array_sum(array_column($forecaster->groups(), 'people')))->toBe($forecast->recipients)
        ->and(array_column(array_merge(...array_column($forecaster->advice(), 'leave_out')), 'verdict'))->not->toContain('risky');

    $forecaster->add(EngagementTier::Silent, $rates->risk(MailboxProvider::Apple, AddressVerdict::Proven));

    expect(array_sum(array_column($forecaster->groups(), 'people')))->toBe($forecast->recipients + 1);
});

it('counts the days a pace takes by what its minutes and hours let it send', function (): void {
    $days = fn (int $people, array $pace): int => people(forecaster(pace: $pace), $people, chanceOf(10))->forecast()->days;

    expect($days(220, []))->toBe(2)
        ->and($days(221, []))->toBe(3)
        // 600 a day by the minute, for all that the day may hold more.
        ->and($days(1800, ['first_day' => 5000, 'per_minute' => 10, 'sending_hours' => ['09:00', '10:00']]))->toBe(3)
        ->and($days(1801, ['first_day' => 5000, 'per_minute' => 10, 'sending_hours' => ['23:30', '00:30']]))->toBe(4);
});

it('warns in words a check\'s row shows whole, for a campaign to nine million', function (): void {
    $read = ['recipients' => 9_999_999, 'expected' => 999_999.9, 'pause' => 100, 'window' => ['emails' => 9_999, 'from' => 8_999_999, 'to' => 9_999_999, 'expected' => 9_999.9, 'pauses_at' => 9_999, 'day' => 9_999, 'limits' => 'campaign'], 'days' => 9_999];
    $words = fn (bool $heard, bool $guessed, int $pause): string => (new ReflectionMethod(Forecaster::class, 'warning'))->invoke(forecaster(heard: $heard), [...$read, 'pause' => $pause], $guessed, 9_999_998);

    foreach ([[true, true, 100], [false, false, 100], [true, false, 100], [true, false, 25]] as $wording) {
        expect(strlen($words(...$wording)))->toBeLessThanOrEqual(CheckSummary::MESSAGE_LENGTH);
    }

    // With the hold back the verified order names beside it.
    $number = fn (int|float $value): string => number_format($value, is_float($value) && floor($value) !== $value ? 1 : 0);
    $longest = $words(true, false, 100).(new ReflectionMethod(Forecaster::class, 'holdBackWords'))->invoke(null, $number, 9_999_999_000, 9_999_999_999);

    expect($longest)->toContain('hold_back')->and(strlen($longest))->toBeLessThanOrEqual(CheckSummary::MESSAGE_LENGTH);
});
