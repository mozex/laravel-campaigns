<?php

declare(strict_types=1);

use Mozex\Campaigns\Actions\CheckAddressesAction;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\CheckResult;
use Mozex\Campaigns\Addresses\ListHealth;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Reports\ListSummary;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Calls every address that starts with an a impossible.
 */
class NoLetterACheck implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        return str_starts_with($address->local, 'a') ? AddressFinding::fail('letter_a') : AddressFinding::pass();
    }
}

/*
 * The numbers a person judges a check by come from four places: the dry run,
 * the run, list health before it, and the database after it. Days made up at
 * random (people joining, addresses moved by a query, rules coming and
 * going, domains dying and coming back, mail proving or failing addresses,
 * a run over one list or everyone)
 * hold them to one answer, the people a list loses to their Gmail inbox
 * included, which a list's own count leaves out. The seeds make the days the
 * same every time, and
 * the two past the first twenty caught people counted twice.
 */
it('counts the same people in the dry run, the run, list health and the database, whatever happened since', function (int $seed): void {
    mt_srand($seed);
    $evidence = new Randomizer(new Mt19937($seed));
    $list = CampaignList::factory()->create(['is_default' => true]);
    $domains = ['one.io', 'two.io', 'three.io', 'four.io', 'gmail.com', 'reserved.test'];
    $domain = fn (): string => $domains[mt_rand(0, 5)];
    $chance = fn (int $in): bool => mt_rand(1, $in) === 1;
    $undeliverable = fn (): array => Verdicts::where(Subscriber::query()->notStopped(), AddressVerdict::Undeliverable)->pluck('id')->all();

    $join = function (string $tag) use ($list, $domain, $chance): void {
        foreach (range(1, 12) as $n) {
            $person = [
                'email' => chr(mt_rand(97, 100)).$tag.$n.($chance(2) ? 'lastname' : '').'@'.$domain(),
                ...$chance(6) ? ['opted_out_at' => now()] : [],
            ];
            $chance(2) ? subscriberOn([$list], $person) : Subscriber::factory()->create($person);
        }
    };
    $join('p');

    // Spellings of few Gmail inboxes, from a stream of their own too, some on
    // the list, some opted out or blocked, some as rows from before the 1.1
    // migration hold them.
    $spell = function (int $people) use ($list, $evidence): void {
        foreach (range(1, $people) as $n) {
            $person = [
                'email' => ['longname', 'long.name', 'l.ongname', 'othername', 'other.name', 'thirdname'][$evidence->getInt(0, 5)].'+'.Subscriber::query()->max('id').$n.'@gmail.com',
                ...$evidence->getInt(1, 9) === 1 ? ['opted_out_at' => now()] : [],
                ...$evidence->getInt(1, 12) === 1 ? ['blocked_at' => now()] : [],
            ];
            $row = $evidence->getInt(1, 4) > 1 ? subscriberOn([$list], $person) : Subscriber::factory()->create($person);
            $evidence->getInt(1, 3) === 1 && Subscriber::query()->whereKey($row->id)->toBase()->update(['inbox' => null]);
        }
    };
    $spell(10);

    foreach (range(1, 4) as $day) {
        $this->travel(1)->day();
        $evidence->getInt(1, 2) === 1 && $spell(3);
        $chance(3) && $join("q{$day}x");
        $chance(4) && config()->set('campaigns.addresses.checks.letter_a', $chance(2) ? NoLetterACheck::class : null);
        $chance(3) && Subscriber::query()->whereKey(Subscriber::query()->orderBy('id')->skip(mt_rand(0, 11))->value('id'))->toBase()->update(['email' => "moved{$day}person@{$domain()}"]);
        $chance(3) && Domain::query()->where('domain', $domain())->update(['check_after' => null]);

        // What mail showed meanwhile, from a stream of its own so the days
        // above stay the ones the seeds were picked for: proof and failures
        // the feedback wrote, mail the check's own read finds, and a dead
        // domain that mail reached.
        $someone = fn (): ?int => Subscriber::query()->orderBy('id')->skip($evidence->getInt(0, 11))->value('id');
        $evidence->getInt(1, 3) === 1 && Subscriber::query()->whereKey($someone())->toBase()->update(['proven_at' => now()->subDays($evidence->getInt(0, 40))]);
        $evidence->getInt(1, 4) === 1 && Subscriber::query()->whereKey($someone())->toBase()->update(['failed_at' => now()->subDays($evidence->getInt(0, 3))]);

        if ($evidence->getInt(1, 2) === 1 && ($mailed = Subscriber::query()->find($someone())) !== null) {
            CampaignMessage::factory()->for($mailed)->create(['status' => MessageStatus::Delivered, 'delivered_at' => now()->subDays($evidence->getInt(1, 40))]);
        }

        $evidence->getInt(1, 4) === 1 && Domain::query()->where('domain', $domains[$evidence->getInt(0, 5)])->whereIn('state', ['dead', 'dead_once'])
            ->update(['state' => 'unknown', 'dead_at' => null, 'check_after' => null]);

        $servers = array_map(fn (string $name): string|array => $name === 'gmail.com' || ! $chance(3) ? 'mx.example.io' : [], array_combine($domains, $domains));
        $scope = $chance(2) ? AddressScope::everyone() : AddressScope::list($list);
        $check = function (bool $write) use ($scope, $servers, $domains): CheckResult {
            resolveDomains($servers, [...array_fill_keys($domains, []), 'mx.example.io' => '93.184.216.34']);

            return app(CheckAddressesAction::class)->execute(write: $write, scope: $scope);
        };

        $before = $undeliverable();
        $due = app(ListHealth::class)->of($scope)['due'];
        $dry = $check(false);
        expect($undeliverable())->toBe($before);

        $real = $check(true);
        $new = array_diff($undeliverable(), $before);
        $inScope = array_intersect($new, $scope->query()->pluck('id')->all());
        $inDatabase = array_map(
            fn (AddressVerdict $verdict): int => Verdicts::where($scope->query()->notStopped(), $verdict)->count(),
            array_combine(array_column(AddressVerdict::cases(), 'value'), AddressVerdict::cases()),
        );

        expect($real->newlyUndeliverable)->toBe(count($new), "day {$day}")
            ->and(AddressRun::query()->orderByDesc('id')->value('newly_undeliverable'))->toBe(count($new), "day {$day}")
            ->and($dry)->toEqual($real)
            ->and(array_sum($real->undeliverableBy))->toBe(count($new), "day {$day}")
            ->and($real->verdicts['after'])->toBe($inDatabase)
            ->and(app(ListHealth::class)->of($scope)['by_verdict'])->toBe($inDatabase)
            ->and(count($inScope))->toBeLessThanOrEqual($due['undeliverable'] + $due['unconfirmed']);

        // What the rules leave of the list, as the database counts it.
        $counts = $real->lists[$list->key];
        expect($counts['people'] - $counts['undeliverable_after'] - $counts['inbox_stopped'] - $counts['inbox_repeated'])
            ->toBe(ListSummary::rows([$list])[0]['mailable'], "day {$day}");
    }
})->with([...range(1, 20), 165, 208]);
