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
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;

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
 * going, domains dying and coming back, a run over one list or everyone)
 * hold them to one answer. The seeds make the days the same every time, and
 * the two past the first twenty caught people counted twice.
 */
it('counts the same people in the dry run, the run, list health and the database, whatever happened since', function (int $seed): void {
    mt_srand($seed);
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

    foreach (range(1, 4) as $day) {
        $this->travel(1)->day();
        $chance(3) && $join("q{$day}x");
        $chance(4) && config()->set('campaigns.addresses.checks.letter_a', $chance(2) ? NoLetterACheck::class : null);
        $chance(3) && Subscriber::query()->whereKey(Subscriber::query()->orderBy('id')->skip(mt_rand(0, 11))->value('id'))->toBase()->update(['email' => "moved{$day}person@{$domain()}"]);
        $chance(3) && Domain::query()->where('domain', $domain())->update(['check_after' => null]);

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
            ->and($real->verdicts['after'])->toBe($inDatabase)
            ->and(app(ListHealth::class)->of($scope)['by_verdict'])->toBe($inDatabase)
            ->and(count($inScope))->toBeLessThanOrEqual($due['undeliverable'] + $due['unconfirmed']);
    }
})->with([...range(1, 20), 165, 208]);
