<?php

declare(strict_types=1);

use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;

/**
 * 120 people with every fact a verdict rests on, on every provider: domains
 * with a row and without one, an address with no domain to keep, and rows
 * from before the 1.1 migration a check has read.
 */
function filteredCrowd(int $seed): CampaignList
{
    mt_srand($seed);
    $list = CampaignList::factory()->create();
    $one = fn (array $of): mixed => $of[mt_rand(0, count($of) - 1)];

    Domain::factory()->dead()->create(['domain' => 'old-shop.io']);
    Domain::factory()->create(['domain' => 'once.io', 'state' => DomainState::DeadOnce]);
    Domain::factory()->create(['domain' => 'parked.io', 'parked' => true]);
    Domain::factory()->create(['domain' => 'gmail.com', 'provider' => 'gmail']);
    Domain::factory()->create(['domain' => 'outlook.com', 'provider' => 'microsoft']);

    foreach (range(1, 120) as $i) {
        $person = subscriberOn([$list], [
            'email' => "p{$i}@".$one(['gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.co.uk', 'yahoo.com', 'icloud.com', 'old-shop.io', 'once.io', 'parked.io', 'company.io', '[192.0.2.1]']),
        ]);
        $person->forceFill([
            'address_state' => $one(['pass', 'pass', 'warn', 'fail', null]),
            'address_checked_at' => $one([now(), now(), now(), null]),
            'proven_at' => mt_rand(0, 3) ? null : now()->subDays(mt_rand(1, 900)),
            'failed_at' => mt_rand(0, 9) ? null : now()->subDays(mt_rand(1, 400)),
            'real_person_at' => mt_rand(0, 4) ? null : now()->subDay(),
        ])->save();
    }

    return $list;
}

it('narrows to each verdict and provider as the preview counts them', function (string $driver): void {
    useDatabase($driver);
    // So the undeliverable stay among the recipients the preview counts.
    config()->set('campaigns.addresses.leave_out_undeliverable', false);
    $list = filteredCrowd(5);
    $preview = fn (array $filters): array => (new CampaignAudience([$list->id], new AudienceDefinition(filters: $filters === [] ? null : SubscriberFilters::fromArray($filters))))->preview()->toArray();
    $everyone = $preview([]);

    expect(array_filter($everyone['by_verdict']))->toHaveCount(6)
        ->and(array_filter($everyone['by_provider']))->toHaveCount(5);

    foreach (AddressVerdict::cases() as $verdict) {
        $narrowed = $preview(['verdicts' => [$verdict->value]]);

        expect($narrowed['recipients'])->toBe($everyone['by_verdict'][$verdict->value], $verdict->value)
            ->and($narrowed['by_verdict'][$verdict->value])->toBe($narrowed['recipients']);
    }

    foreach (MailboxProvider::cases() as $provider) {
        $narrowed = $preview(['providers' => [$provider->value]]);

        expect($narrowed['recipients'])->toBe($everyone['by_provider'][$provider->value], $provider->value)
            ->and($narrowed['by_provider'][$provider->value])->toBe($narrowed['recipients']);
    }

    expect($preview(['verdicts' => ['risky', 'unknown'], 'providers' => ['gmail', 'other']])['recipients'])
        ->toBe($preview(['verdicts' => ['risky'], 'providers' => ['gmail']])['recipients']
            + $preview(['verdicts' => ['risky'], 'providers' => ['other']])['recipients']
            + $preview(['verdicts' => ['unknown'], 'providers' => ['gmail']])['recipients']
            + $preview(['verdicts' => ['unknown'], 'providers' => ['other']])['recipients']);
})->with('databases');

it('finds the people of any set of verdicts in one query, as each verdict\'s own finds them', function (string $driver): void {
    useDatabase($driver);
    $list = filteredCrowd(6);
    $ids = fn (array $verdicts): array => Verdicts::whereAny(Subscriber::query()->whereHas('subscriptions', fn ($query) => $query->where('list_id', $list->id)), $verdicts)->orderBy('id')->pluck('id')->all();
    $each = [];

    foreach (AddressVerdict::cases() as $verdict) {
        $each[$verdict->value] = $ids([$verdict]);
    }

    expect(array_sum(array_map(count(...), $each)))->toBe(120);
    $cases = AddressVerdict::cases();

    // Every set of the six.
    for ($mask = 1; $mask < 2 ** count($cases); $mask++) {
        $set = array_values(array_filter($cases, fn (AddressVerdict $verdict, int $at): bool => ($mask >> $at & 1) === 1, ARRAY_FILTER_USE_BOTH));
        $expected = array_merge(...array_map(fn (AddressVerdict $verdict): array => $each[$verdict->value], $set));
        sort($expected);

        expect($ids($set))->toBe($expected, implode(',', array_column($set, 'value')));
    }
})->with('databases');

it('reads the filters back as it took them, and refuses values it doesn\'t know', function (): void {
    $filters = SubscriberFilters::fromArray(['verdicts' => ['risky', 'unknown'], 'providers' => ['yahoo']]);

    expect($filters->toArray())->toBe(['verdicts' => ['risky', 'unknown'], 'providers' => ['yahoo']])
        ->and(fn () => SubscriberFilters::fromArray(['verdicts' => ['bouncy']]))->toThrow(CampaignsException::class, 'proven, likely, unknown, risky, undeliverable, unchecked')
        ->and(fn () => SubscriberFilters::fromArray(['providers' => ['aol']]))->toThrow(CampaignsException::class, 'gmail, microsoft, yahoo, apple, other');
});

it('refuses providers while an address from before 1.1 has no domain kept, and not for one with no domain to keep', function (): void {
    $list = CampaignList::factory()->create();
    $odd = subscriberOn([$list], ['email' => 'odd@[192.0.2.1]']);
    $filters = SubscriberFilters::fromArray(['providers' => ['other']]);

    expect($odd->domain)->toBeNull()
        ->and($filters->apply(Subscriber::query())->pluck('id')->all())->toBe([$odd->id]);

    $old = subscriberOn([$list], ['email' => 'old@example.org']);
    Subscriber::query()->whereKey($old->id)->toBase()->update(['domain' => null, 'inbox' => null]);

    expect(fn () => $filters->apply(Subscriber::query())->count())->toThrow(CampaignsException::class, 'campaigns:check-addresses --force');

    // Once a check has read it, an address keeps its domain as it read it.
    Subscriber::query()->whereKey($old->id)->toBase()->update(['domain' => 'example.org', 'address_checked_at' => now()]);

    expect($filters->apply(Subscriber::query())->count())->toBe(2);
});

it('refuses providers before the 1.1 migration, and reads everyone as unchecked', function (): void {
    $list = CampaignList::factory()->create();
    subscriberOn([$list], ['email' => 'ann@gmail.com']);
    withoutAddressStub();

    expect(fn () => SubscriberFilters::fromArray(['providers' => ['gmail']])->apply(Subscriber::query())->count())->toThrow(CampaignsException::class, 'php artisan migrate')
        ->and(SubscriberFilters::fromArray(['verdicts' => ['unchecked']])->apply(Subscriber::query())->count())->toBe(1)
        ->and(SubscriberFilters::fromArray(['verdicts' => ['proven', 'unknown']])->apply(Subscriber::query())->count())->toBe(0);
});

it('leaves a person out of not_received when their Gmail inbox received the campaign through another spelling', function (string $driver): void {
    useDatabase($driver);
    $list = CampaignList::factory()->create();
    $campaign = Campaign::factory()->create(['key' => 'spring']);
    $mailed = subscriberOn([$list], ['email' => 'ann.lee@gmail.com']);
    $spelling = subscriberOn([$list], ['email' => 'annlee+news@gmail.com']);
    $failedOn = subscriberOn([$list], ['email' => 'bob@gmail.com']);
    $failedSpelling = subscriberOn([$list], ['email' => 'b.o.b@gmail.com']);
    $elsewhere = subscriberOn([$list], ['email' => 'cat@example.org']);
    CampaignMessage::factory()->for($campaign)->for($mailed)->create(['status' => MessageStatus::Delivered]);
    CampaignMessage::factory()->for($campaign)->for($failedOn)->create(['status' => MessageStatus::Failed]);

    $missed = SubscriberFilters::fromArray(['campaigns' => [['campaign' => 'spring', 'outcome' => 'not_received']]])
        ->apply(Subscriber::query())->orderBy('id')->pluck('id')->all();

    expect($missed)->toBe([$failedOn->id, $failedSpelling->id, $elsewhere->id])
        ->and($spelling->id)->not->toBeIn($missed);
})->with('databases');
