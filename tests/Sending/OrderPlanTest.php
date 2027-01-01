<?php

declare(strict_types=1);

use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Sending\OrderPlan;

/**
 * The plan's streams in the order they go, and how many of each go.
 *
 * @param  array<string, int>  $counts
 * @return array{0: list<string>, 1: array<string, int>}
 */
function planned(array $counts, int $firstDay = 0, ?int $holdBack = null): array
{
    $order = [];
    $kept = OrderPlan::plan($counts, $firstDay, $holdBack, function (string $stream) use (&$order): void {
        $order[] = $stream;
    });

    return [$order, $kept];
}

function streamOf(AddressVerdict $verdict, ?int $chance = 50, EngagementTier $tier = EngagementTier::Silent, MailboxProvider $turn = MailboxProvider::Other): string
{
    return OrderPlan::stream($tier, new Risk(MailboxProvider::Other, $verdict, null, $chance), $turn);
}

it('names a stream by class, tier and turn, the rest\'s by turn, chance and tier', function (): void {
    expect(streamOf(AddressVerdict::Proven, 50, EngagementTier::Active, MailboxProvider::Yahoo))->toBe('s012')
        ->and(streamOf(AddressVerdict::Likely, 50, EngagementTier::Engaged, MailboxProvider::Gmail))->toBe('s100')
        ->and(streamOf(AddressVerdict::Unknown, 280, EngagementTier::Engaged, MailboxProvider::Microsoft))->toBe('r1002800')
        ->and(streamOf(AddressVerdict::Unchecked, 800))->toBe('r4008002')
        ->and(streamOf(AddressVerdict::Risky, null))->toBe('r4100012')
        ->and(OrderPlan::chance('r1002800'))->toBe(280)
        ->and(OrderPlan::chance('r4100012'))->toBeNull()
        ->and(OrderPlan::chance('s012'))->toBeNull();
});

it('sends the proven, then the likely, the tiers in order within each, whatever order they come in', function (): void {
    [$order] = planned([
        streamOf(AddressVerdict::Likely, tier: EngagementTier::Engaged) => 1,
        streamOf(AddressVerdict::Proven, tier: EngagementTier::Silent) => 1,
        streamOf(AddressVerdict::Proven, tier: EngagementTier::Engaged) => 1,
        streamOf(AddressVerdict::Proven, tier: EngagementTier::Active) => 1,
    ]);

    expect($order)->toBe(['s004', 's014', 's024', 's104']);
});

it('spreads the mailbox providers in proportion to their numbers, never using one up early', function (): void {
    [$order] = planned([
        streamOf(AddressVerdict::Proven, turn: MailboxProvider::Gmail) => 6,
        streamOf(AddressVerdict::Proven, turn: MailboxProvider::Microsoft) => 3,
        streamOf(AddressVerdict::Proven, turn: MailboxProvider::Yahoo) => 1,
    ]);

    $turns = array_map(fn (string $stream): string => $stream[3], $order);

    // Gmail's at 1/12, 3/12 ..., Microsoft's at 2/12, 6/12, 10/12, Yahoo's
    // at 6/12, after Microsoft's on the tie.
    expect(implode('', $turns))->toBe('0100120010')
        // Each half carries its share of the largest.
        ->and(array_count_values(array_slice($turns, 0, 5))['0'])->toBe(3);
});

it('gives the first day to the safe alone, then spreads the rest evenly by their expected bounces', function (): void {
    $proven = streamOf(AddressVerdict::Proven, turn: MailboxProvider::Gmail);
    $unknown = streamOf(AddressVerdict::Unknown, 100);
    [$order] = planned([$proven => 300, $unknown => 50], firstDay: 100);
    $at = array_keys(array_filter($order, fn (string $stream): bool => $stream === $unknown));

    expect(array_slice($order, 0, 100))->each->toBe($proven)
        ->and($at)->toHaveCount(50)
        // One in five of the 250 after the first day, from its start to its end.
        ->and($at[0])->toBeLessThan(105)
        ->and(end($at))->toBeGreaterThan(345);

    foreach (array_slice($at, 1) as $i => $place) {
        expect($place - $at[$i])->toBeIn([4, 5, 6]);
    }
});

it('spreads the riskier of the rest more thinly, its expected bounces even through the campaign', function (): void {
    $proven = streamOf(AddressVerdict::Proven);
    $low = streamOf(AddressVerdict::Unknown, 100);
    $high = streamOf(AddressVerdict::Risky, 900);
    [$order] = planned([$proven => 1000, $low => 90, $high => 10]);
    $chances = array_map(fn (string $stream): int => OrderPlan::chance($stream) ?? 0, $order);

    // Every tenth of the campaign carries about a tenth of the 1.8 expected.
    foreach (array_chunk($chances, 110) as $tenth) {
        expect(array_sum($tenth) / 10_000)->toBeGreaterThan(0.09)->toBeLessThan(0.3);
    }

    // The riskier spread through the rest, never left for its end.
    $high = array_keys($order, $high);

    expect(min($high))->toBeLessThan(275)->and(max($high))->toBeGreaterThan(825);
});

it('takes turns among the rest too, each turn spreading its chance levels, the lower first on a tie', function (): void {
    [$order] = planned([
        streamOf(AddressVerdict::Unknown, 280, turn: MailboxProvider::Gmail) => 2,
        streamOf(AddressVerdict::Risky, 900, turn: MailboxProvider::Gmail) => 2,
        streamOf(AddressVerdict::Unknown, 1170, turn: MailboxProvider::Yahoo) => 2,
        streamOf(AddressVerdict::Risky, null, turn: MailboxProvider::Yahoo) => 2,
    ]);

    expect($order)->toBe(['r0002802', 'r2011702', 'r0009002', 'r2100012', 'r0002802', 'r2011702', 'r0009002', 'r2100012']);
});

it('sends the rest from the start when nobody is safe, and the safe alone when nobody else is', function (): void {
    $rest = streamOf(AddressVerdict::Unchecked, 280);
    $safe = streamOf(AddressVerdict::Likely);

    expect(planned([$rest => 3], firstDay: 100)[0])->toBe([$rest, $rest, $rest])
        ->and(planned([$safe => 3], firstDay: 1)[0])->toBe([$safe, $safe, $safe])
        ->and(planned([$safe => 2, $rest => 2], firstDay: 100)[0])->toBe([$safe, $safe, $rest, $rest])
        ->and(planned([])[0])->toBe([])
        ->and(planned([$rest => 0, $safe => 1])[0])->toBe([$safe]);
});

it('holds back the rest beyond its expected bounces, lowest chance first, and anyone without a chance', function (): void {
    $proven = streamOf(AddressVerdict::Proven);
    $low = streamOf(AddressVerdict::Unknown, 300, EngagementTier::Silent, MailboxProvider::Yahoo);
    $lowEngaged = streamOf(AddressVerdict::Unknown, 300, EngagementTier::Engaged, MailboxProvider::Other);
    $high = streamOf(AddressVerdict::Risky, 4200);
    $none = streamOf(AddressVerdict::Risky, null);

    // 0.15 expected bounces: five at 3%, the engaged first.
    [$order, $kept] = planned([$proven => 10, $low => 4, $lowEngaged => 3, $high => 5, $none => 2], holdBack: 1_500);

    expect($kept)->toBe([$proven => 10, $lowEngaged => 3, $low => 2, $high => 0, $none => 0])
        ->and($order)->toHaveCount(15)
        ->and(planned([$proven => 10, $low => 4, $none => 2], holdBack: null)[1])->toBe([$proven => 10, $low => 4, $none => 2])
        ->and(planned([$low => 4, $none => 2], holdBack: 0)[1])->toBe([$low => 0, $none => 0])
        ->and(planned([streamOf(AddressVerdict::Unknown, 0) => 3], holdBack: 0)[1])->toBe([streamOf(AddressVerdict::Unknown, 0) => 3]);
});

it('gives each person of a stream one place', function (): void {
    foreach ([...range(1, 400), 1_000, 3_795, 30_030] as $count) {
        $places = array_map(OrderPlan::places($count), range(0, $count - 1));
        sort($places);

        expect($places)->toBe(range(0, $count - 1));
    }
});

it('spreads a run of ids evenly over their stream, and people alike at a regular distance too', function (int $count): void {
    $most = function (Closure $marked) use ($count): int {
        $order = OrderPlan::placed(array_map(fn (int $rank): int => $marked($rank) ? 1 : 0, range(0, $count - 1)));
        $among = $most = array_sum(array_slice($order, 0, 50));

        for ($at = 50; $at < $count; $at++) {
            $most = max($most, $among += $order[$at] - $order[$at - 50]);
        }

        return $most;
    };

    // A quarter of the stream added in one go: 12 or 13 of any 50 when it
    // is spread as evenly as can be, all 50 in id order. The nearest step
    // alone, without a look at its quotients, bunches up to all 50 for most
    // of these counts, and for a thousand only people at a regular distance.
    expect($most(fn (int $rank): bool => $rank >= 0.7 * $count && $rank < 0.95 * $count))->toBeLessThanOrEqual(16);

    // One in so many, as an app's ids may have it: no more bunched than
    // chance would leave them, where the nearest step can give all 50.
    foreach ([2, 5, 10, 13, 21] as $every) {
        expect($most(fn (int $rank): bool => $rank % $every === 0))->toBeLessThanOrEqual((int) ceil(50 / $every) + 8);
    }
})->with([1_000, 3_795, 30_185, 224_925]);

it('plans a million people at once, the rest\'s places compared in whole numbers', function (): void {
    $counts = [
        streamOf(AddressVerdict::Proven, turn: MailboxProvider::Gmail) => 600_000,
        streamOf(AddressVerdict::Likely, turn: MailboxProvider::Microsoft) => 200_000,
        streamOf(AddressVerdict::Unknown, 10_000, turn: MailboxProvider::Yahoo) => 150_000,
        streamOf(AddressVerdict::Risky, null) => 50_000,
    ];
    $sent = 0;
    $started = microtime(true);

    OrderPlan::plan($counts, 100, null, function () use (&$sent): void {
        $sent++;
    });

    expect($sent)->toBe(1_000_000)->and(microtime(true) - $started)->toBeLessThan(10);
});
