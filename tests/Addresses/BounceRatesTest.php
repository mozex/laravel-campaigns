<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Addresses\Risks;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;

/**
 * A campaign's emails to one group: delivered, then bounced hard.
 *
 * @param  array<string, mixed>  $columns
 */
function grouped(Campaign $campaign, string $group, int $delivered, int $hard = 0, array $columns = []): void
{
    $at = now()->subDays(2);
    $columns = ['risk_group' => $group, 'reads_back' => true, ...$columns];
    sends($campaign, $delivered, $columns, $at);
    sends($campaign, $hard, [...$columns, 'status' => MessageStatus::Failed->value, 'delivered_at' => null, 'failed_at' => $at, 'failure_reason' => 'hard_bounce'], $at);
}

/**
 * What today's rates say of a group with nothing against its addresses.
 *
 * @return array{rate: float, low: float, high: float, own_emails: int}
 */
function rateOf(MailboxProvider $provider, AddressVerdict $verdict): array
{
    $rates = BounceRates::current();

    return array_map(fn (int|float $value): int|float => is_float($value) ? round($value, 3) : $value, $rates->of($rates->risk($provider, $verdict)));
}

/**
 * The risk of a subscriber with these facts, read as the passes read it.
 *
 * @param  array<string, mixed>  $facts
 */
function riskOf(string $email, array $facts = [], ?Domain $domain = null): Risk
{
    $subscriber = Subscriber::factory()->create(['email' => $email]);
    $subscriber->forceFill(['address_state' => 'pass', 'address_reasons' => [], 'address_checked_at' => now(), ...$facts])->save();
    $row = Subscriber::query()->toBase()->find($subscriber->id);
    $risks = new Risks(BounceRates::current());
    $risks->load([$row]);

    return $risks->of($row);
}

it('tells apart two people alike but for what a validation said of them', function (): void {
    Domain::factory()->create(['domain' => 'mail.io']);
    $risks = new Risks(new BounceRates);
    $read = function (string $email, ?string $answer, array $reasons = []) use ($risks): Risk {
        $checksum = Address::parse($email)->checksum();
        $subscriber = Subscriber::factory()->create(['email' => $email]);
        $subscriber->forceFill([
            'address_state' => $reasons === [] ? 'pass' : 'warn', 'address_reasons' => $reasons, 'address_checked_at' => now(), 'address_checksum' => $checksum,
            ...$answer === null ? [] : ['validation' => $answer, 'validation_checksum' => $checksum, 'validated_at' => now()],
        ])->save();
        $row = Subscriber::query()->toBase()->select(['id', 'email', ...$risks->columns()])->find($subscriber->id);
        $risks->load([$row]);

        return $risks->of($row);
    };

    expect($read('sam1@mail.io', null)->group())->toBe('other:unknown')
        ->and($read('sam2@mail.io', 'undeliverable'))->group()->toBe('risky:validation')->chance->toBe(5000)
        ->and($read('sam3@mail.io', 'deliverable'))->group()->toBe('other:likely')->chance->toBe(400)
        ->and($read('sam4@mail.io', 'unknown')->group())->toBe('other:unknown')
        ->and($read('info1@mail.io', null, ['role'])->group())->toBe('risky:role')
        ->and($read('info2@mail.io', 'do_not_send', ['role'])->group())->toBe('risky:validation')
        ->and($read('info3@mail.io', 'catch_all', ['role'])->group())->toBe('risky:role')
        ->and($read('info4@mail.io', 'deliverable', ['role'])->group())->toBe('other:likely');

    // On a doubtful domain both are risky again, each for its own reasons,
    // whichever is read first.
    Domain::factory()->create(['domain' => 'parked.io', 'parked' => true]);

    expect($read('asdfgh@parked.io', 'deliverable', ['gibberish'])->group())->toBe('risky:gibberish')
        ->and($read('jane@parked.io', 'deliverable')->group())->toBe('other:risky');
});

it('takes the configured rate of the provider and the verdict until the app has sent anything', function (): void {
    expect(rateOf(MailboxProvider::Gmail, AddressVerdict::Unknown))->rate->toBe(2.8)->own_emails->toBe(0)
        ->and(rateOf(MailboxProvider::Yahoo, AddressVerdict::Unchecked))->rate->toBe(11.7)
        // A provider without a rate of its own takes the others'.
        ->and(rateOf(MailboxProvider::Microsoft, AddressVerdict::Unknown))->rate->toBe(8.0)
        ->and(rateOf(MailboxProvider::Yahoo, AddressVerdict::Likely))->rate->toBe(5.85)
        ->and(rateOf(MailboxProvider::Yahoo, AddressVerdict::Proven))->rate->toBe(0.1)
        ->and(rateOf(MailboxProvider::Other, AddressVerdict::Proven))->rate->toBe(2.0)
        ->and(rateOf(MailboxProvider::Gmail, AddressVerdict::Undeliverable))->rate->toBe(100.0);

    // Wilson's range around 5.6 of 200: 3.430 in the middle, 2.008 either side.
    expect(rateOf(MailboxProvider::Gmail, AddressVerdict::Unknown))->low->toBe(1.423)->high->toBe(5.438);

    config(['campaigns.addresses.rates' => ['providers' => ['microsoft' => 3, 'other' => 'much'], 'proven' => -4, 'likely_share' => 10, 'undeliverable' => 250]]);

    expect(rateOf(MailboxProvider::Microsoft, AddressVerdict::Unknown))->rate->toBe(3.0)
        ->and(rateOf(MailboxProvider::Microsoft, AddressVerdict::Likely))->rate->toBe(0.3)
        ->and(rateOf(MailboxProvider::Gmail, AddressVerdict::Unknown))->rate->toBe(8.0)
        ->and(rateOf(MailboxProvider::Gmail, AddressVerdict::Proven))->rate->toBe(0.0)
        ->and(rateOf(MailboxProvider::Gmail, AddressVerdict::Undeliverable))->rate->toBe(100.0);
});

it('takes the proven rate by provider, or one number for every provider as a config published before had it', function (mixed $proven, float $gmail, float $microsoft, float $other): void {
    config(['campaigns.addresses.rates.proven' => $proven]);

    expect(rateOf(MailboxProvider::Gmail, AddressVerdict::Proven)['rate'])->toBe($gmail)
        ->and(rateOf(MailboxProvider::Microsoft, AddressVerdict::Proven)['rate'])->toBe($microsoft)
        ->and(rateOf(MailboxProvider::Other, AddressVerdict::Proven)['rate'])->toBe($other);
})->with([
    'one number' => [0.5, 0.5, 0.5, 0.5],
    'a provider of its own, the others by "other"' => [['gmail' => 0.3, 'other' => 1.5], 0.3, 1.5, 1.5],
    'one set to null, by "other" too' => [['gmail' => 0.3, 'microsoft' => null, 'other' => 1.5], 0.3, 1.5, 1.5],
    'no "other"' => [['gmail' => 0.3], 0.3, 2.0, 2.0],
    'none' => [null, 2.0, 2.0, 2.0],
]);

it('never estimates a proven address above an unproven one at its provider until its own bounces say so', function (): void {
    config(['campaigns.addresses.rates.providers.other' => 1.2]);

    expect(rateOf(MailboxProvider::Other, AddressVerdict::Unknown)['rate'])->toBe(1.2)
        ->and(rateOf(MailboxProvider::Other, AddressVerdict::Proven)['rate'])->toBe(1.2);

    // The app's own campaigns brought the unproven down, from the shipped rate.
    config(['campaigns.addresses.rates.providers.other' => 8.0]);
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Completed, 'started_at' => now()->subDays(3)]);
    grouped($campaign, 'other:unknown', delivered: 1799, hard: 1);
    Cache::flush();
    $unknown = rateOf(MailboxProvider::Other, AddressVerdict::Unknown)['rate'];

    expect($unknown)->toBe(round(100 * 17 / 2000, 3))
        ->and(rateOf(MailboxProvider::Other, AddressVerdict::Proven))->rate->toBe($unknown)->own_emails->toBe(0)
        ->and(rateOf(MailboxProvider::Gmail, AddressVerdict::Proven))->rate->toBe(0.1);

    // What the proven themselves showed counts whole.
    grouped($campaign, 'other:proven', delivered: 90, hard: 10);
    Cache::flush();

    expect(rateOf(MailboxProvider::Other, AddressVerdict::Proven))->rate->toBe(round(100 * (0.0085 * 200 + 10) / 300, 3))->own_emails->toBe(100);
});

it('keeps a published number for the proven whole, and fills a published map in from the defaults', function (mixed $published, mixed $merged): void {
    bootWithConfig(['campaigns' => ['addresses' => ['rates' => ['proven' => $published]]]]);

    expect(config('campaigns.addresses.rates.proven'))->toEqual($merged)
        ->and(config('campaigns.addresses.rates.providers.gmail'))->toBe(2.8);
})->with([
    'a number' => [0.5, 0.5],
    'a map' => [['other' => 1], ['gmail' => 0.1, 'microsoft' => 0.1, 'yahoo' => 0.1, 'apple' => 0.1, 'other' => 1]],
]);

it('has the docs state the rates the config ships', function (): void {
    $rates = config('campaigns.addresses.rates');
    $docs = (string) file_get_contents(__DIR__.'/../../docs/lists-and-subscribers/address-checks.md');
    $row = fn (string $who, int|float $first, int|float $proven): string => "| {$who} | {$first}% | {$proven}% |";

    expect($docs)->toContain($row('Gmail', $rates['providers']['gmail'], $rates['proven']['gmail']))
        ->toContain($row('Yahoo and AOL', $rates['providers']['yahoo'], $rates['proven']['yahoo']))
        ->toContain($row('Outlook, Hotmail and iCloud', $rates['providers']['microsoft'] ?? $rates['providers']['other'], $rates['proven']['microsoft']))
        ->toContain($row('Everyone else, business domains included', $rates['providers']['other'], $rates['proven']['other']))
        ->and($rates['proven']['apple'])->toBe($rates['proven']['microsoft'])
        ->and($rates['providers']['apple'] ?? $rates['providers']['other'])->toBe($rates['providers']['microsoft'] ?? $rates['providers']['other'])
        // "half the rate"
        ->and($rates['likely_share'])->toBe(50);

    foreach ($rates['reasons'] as $reason => $rate) {
        expect($docs)->toContain("`{$reason}` {$rate}%");
    }
});

it('lets the app\'s own results outweigh the configured rate as they add up', function (string $driver): void {
    useDatabase($driver);
    $few = Campaign::factory()->create(['status' => CampaignStatus::Completed, 'started_at' => now()->subDays(3)]);
    grouped($few, 'yahoo:unknown', delivered: 9, hard: 1);

    // 23.4 of the 200 the rate stands for, and 1 of 10.
    expect(rateOf(MailboxProvider::Yahoo, AddressVerdict::Unknown))->rate->toBe(round(100 * 24.4 / 210, 3))->own_emails->toBe(10)
        ->and(rateOf(MailboxProvider::Gmail, AddressVerdict::Unknown))->own_emails->toBe(0);

    Cache::flush();
    grouped($few, 'yahoo:unknown', delivered: 1784, hard: 6);

    expect(rateOf(MailboxProvider::Yahoo, AddressVerdict::Unknown))->rate->toBe(round(100 * 30.4 / 2000, 3))->own_emails->toBe(1800);
})->with('databases');

it('counts only emails whose outcome says something about the address', function (string $driver): void {
    useDatabase($driver);
    // Paused for its bounces and left so: what it showed counts.
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Paused, 'started_at' => now()->subDays(3)]);
    $group = 'other:unknown';
    grouped($campaign, $group, delivered: 60, hard: 10);
    sends($campaign, 5, ['risk_group' => $group, 'reads_back' => true, 'status' => 'failed', 'delivered_at' => null, 'failed_at' => now()->subDays(2), 'failure_reason' => 'soft_bounce'], now()->subDays(2));
    // Delivered first, bounced after: one email, a bounce.
    sends($campaign, 5, ['risk_group' => $group, 'reads_back' => true, 'status' => 'failed', 'failed_at' => now()->subDay(), 'failure_reason' => 'hard_bounce'], now()->subDays(2));

    // Nothing came back, the sender was refused, the driver hears nothing,
    // the freeze estimated nothing, it never left, or it came back today.
    sends($campaign, 50, ['risk_group' => $group, 'reads_back' => true, 'status' => 'sent', 'delivered_at' => null], now()->subDays(2));
    sends($campaign, 50, ['risk_group' => $group, 'reads_back' => true, 'status' => 'failed', 'delivered_at' => null, 'failed_at' => now()->subDays(2), 'failure_reason' => 'sender_blocked'], now()->subDays(2));
    sends($campaign, 50, ['risk_group' => $group, 'reads_back' => false], now()->subDays(2));
    sends($campaign, 50, ['reads_back' => true], now()->subDays(2));
    sends($campaign, 50, ['risk_group' => $group, 'reads_back' => true, 'status' => 'pending', 'sent_at' => null, 'delivered_at' => null]);
    sends($campaign, 50, ['risk_group' => $group, 'reads_back' => true], now());

    expect(rateOf(MailboxProvider::Other, AddressVerdict::Unknown))->own_emails->toBe(80)->rate->toBe(round(100 * 31 / 280, 3));
})->with('databases');

it('never lets the unchecked learn, since people mailed for years and people never mailed are among them', function (): void {
    $campaign = Campaign::factory()->create(['started_at' => now()->subDays(3)]);
    grouped($campaign, 'gmail:unchecked', delivered: 5000);

    expect(rateOf(MailboxProvider::Gmail, AddressVerdict::Unchecked))->rate->toBe(2.8)->own_emails->toBe(0);
});

it('reads no more than it must: none of a campaign from before the estimates, and no end of emails that teach nothing', function (string $driver): void {
    useDatabase($driver);
    $campaigns = Campaign::factory()->count(4)->sequence(fn (Sequence $sequence): array => ['started_at' => now()->subDays(2 + $sequence->index)])->create();
    $rates = new class extends BounceRates
    {
        public const ENOUGH = 20;

        protected const MOST_READ = 100;
    };
    $name = new Risk(MailboxProvider::Gmail, AddressVerdict::Unknown, null, 0);
    $counted = 0;
    DB::listen(function (QueryExecuted $query) use (&$counted): void {
        $counted += (int) str_contains($query->sql, 'group by');
    });

    // The newest from before the migration, then one to people no check had
    // read, which would be enough if they taught anything.
    sends($campaigns[0], 30, ['reads_back' => true], now()->subDays(2));
    grouped($campaigns[1], 'gmail:unchecked', delivered: 30);
    grouped($campaigns[2], 'gmail:unknown', delivered: 30);
    grouped($campaigns[3], 'gmail:unknown', delivered: 30);

    expect($rates::current()->of($name)['own_emails'])->toBe(30)->and($counted)->toBe(2);

    // A driver that reads nothing back teaches nothing, however much it sent.
    Cache::flush();
    $counted = 0;
    CampaignMessage::query()->whereKeyNot(0)->update(['reads_back' => false]);
    grouped($campaigns[1], 'gmail:unknown', delivered: 70, columns: ['reads_back' => false]);

    expect($rates::current()->of($name)['own_emails'])->toBe(0)->and($counted)->toBe(1);
})->with('databases');

it('counts the results once a day, as the day began, and the newest campaigns until there are enough', function (): void {
    $this->travelTo(now()->startOfDay()->addHours(9));
    $old = Campaign::factory()->create(['started_at' => now()->subDays(9)]);
    $new = Campaign::factory()->create(['started_at' => now()->subDays(3)]);
    grouped($new, 'gmail:unknown', delivered: 30);
    grouped($old, 'gmail:unknown', delivered: 40);

    $enough = new class extends BounceRates
    {
        public const ENOUGH = 30;
    };
    $name = new Risk(MailboxProvider::Gmail, AddressVerdict::Unknown, null, 0);

    expect($enough::current()->of($name)['own_emails'])->toBe(30);
    Cache::flush();
    expect(BounceRates::current()->of($name)['own_emails'])->toBe(70);

    grouped($new, 'gmail:unknown', delivered: 30);
    expect(BounceRates::current()->of($name)['own_emails'])->toBe(70);

    // A changed rate shows at once, the kept results beside it.
    config(['campaigns.addresses.rates.providers.gmail' => 10]);
    expect(round(BounceRates::current()->of($name)['rate'], 3))->toBe(round(100 * 20 / 270, 3));

    $this->travel(1)->days();
    expect(BounceRates::current()->of($name)['own_emails'])->toBe(100);
});

it('goes on with the configured rates when the results can\'t be read, telling no query', function (): void {
    Exceptions::fake();
    Cache::flush();
    DB::statement('alter table campaign_messages rename to elsewhere');
    Campaign::factory()->create(['started_at' => now()->subDays(3)]);

    expect(rateOf(MailboxProvider::Gmail, AddressVerdict::Unknown))->rate->toBe(2.8);
    Exceptions::assertReported(fn (DatabaseFailedException $exception): bool => str_contains($exception->getMessage(), 'counting how earlier campaigns bounced') && ! str_contains($exception->getMessage(), 'risk_group') && $exception->getPrevious() === null);
});

describe('the risk of an address', function (): void {
    it('goes by its provider and verdict, or by the reason that goes with more', function (): void {
        expect(riskOf('mia@yahoo.com'))->group()->toBe('yahoo:unknown')->chance->toBe(1170)
            ->and(riskOf('info@company.io', ['address_state' => 'warn', 'address_reasons' => ['role']]))->group()->toBe('risky:role')->chance->toBe(900)
            // The highest of several.
            ->and(riskOf('xkqjz@company.io', ['address_state' => 'warn', 'address_reasons' => ['role', 'gibberish']]))->group()->toBe('risky:gibberish')->chance->toBe(4200)
            // One that goes with fewer than the provider sets nothing, and
            // nor does one the config gives no rate.
            ->and(riskOf('info@yahoo.com', ['address_state' => 'warn', 'address_reasons' => ['role', 'test_name']]))->group()->toBe('yahoo:risky')->chance->toBe(1170);

        config(['campaigns.addresses.rates.reasons' => ['role' => null, 'our_own' => 60]]);

        expect(riskOf('sales@company.io', ['address_state' => 'warn', 'address_reasons' => ['role', 'our_own']]))->group()->toBe('risky:our_own')->chance->toBe(6000);
    });

    it('takes mail that arrived over what is against the address, and knows nothing of one no check has read', function (): void {
        expect(riskOf('info@company.io', ['address_state' => 'warn', 'address_reasons' => ['role'], 'proven_at' => now()->subWeek()]))->group()->toBe('other:proven')->chance->toBe(200)
            ->and(riskOf('sales@company.io', ['address_state' => 'warn', 'address_reasons' => ['role'], 'address_checked_at' => null]))->group()->toBe('other:unchecked')->chance->toBe(800)
            ->and(riskOf('jd@gmail.com', ['address_state' => 'fail', 'address_reasons' => ['gmail_name']]))->group()->toBe('gmail:undeliverable')->chance->toBe(10000);
    });

    it('gives no chance to anyone on a domain that takes no mail, whatever else is known', function (): void {
        Domain::factory()->dead()->create(['domain' => 'old-shop.io']);
        Domain::factory()->create(['domain' => 'fading.io', 'state' => DomainState::DeadOnce, 'reason' => 'no_records']);
        Domain::factory()->create(['domain' => 'address-only.io', 'state' => DomainState::AddressOnly]);

        expect(riskOf('mia@old-shop.io'))->group()->toBe('undeliverable:dead')->chance->toBeNull()
            ->and(riskOf('mia@fading.io', ['address_state' => 'warn', 'address_reasons' => ['role']]))->group()->toBe('risky:dead_once')->chance->toBeNull()
            ->and(riskOf('sam@fading.io', ['proven_at' => now()->subWeek()]))->group()->toBe('proven:dead_once')->chance->toBeNull()
            ->and(riskOf('mia@address-only.io'))->group()->toBe('risky:a_only')->chance->toBe(3900);
    });

    it('takes the domain from the address where the row holds none yet', function (): void {
        Domain::factory()->dead()->create(['domain' => 'old-shop.io']);
        Domain::factory()->create(['domain' => 'company.io', 'check_after' => now()->addDay()]);
        $rows = [];

        foreach (['mia@old-shop.io', 'mia@company.io', 'mia@never-seen.io'] as $email) {
            $rows[] = Subscriber::factory()->create(['email' => $email])->id;
        }

        Subscriber::query()->toBase()->update(['domain' => null, 'inbox' => null]);
        $rows = Subscriber::query()->toBase()->whereIn('id', $rows)->orderBy('id')->get();
        $risks = new Risks(new BounceRates);
        $risks->load($rows);

        expect($risks->domainsDue())->toBe(1)
            ->and($risks->of($rows[0])->group())->toBe('unchecked:dead')
            ->and($risks->of($rows[1])->group())->toBe('other:unchecked');
    });

    it('learns about a reason apart from the other risky', function (): void {
        $campaign = Campaign::factory()->create(['started_at' => now()->subDays(3)]);
        grouped($campaign, 'risky:gibberish', delivered: 795, hard: 5);

        expect(riskOf('xkqjz@company.io', ['address_state' => 'warn', 'address_reasons' => ['gibberish']]))->group()->toBe('risky:gibberish')->chance->toBe((int) round(10000 * 89 / 1000))
            ->and(riskOf('info@company.io', ['address_state' => 'warn', 'address_reasons' => ['role']]))->chance->toBe(900);
    });

    it('reads back each group\'s parts', function (): void {
        expect(Risk::named('yahoo:unknown'))->toBe(['provider' => 'yahoo', 'verdict' => 'unknown', 'reason' => null])
            ->and(Risk::named('risky:gibberish'))->toBe(['provider' => null, 'verdict' => 'risky', 'reason' => 'gibberish']);
    });
});
