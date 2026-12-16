<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Mozex\Campaigns\Addresses\ListHealth;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Mcp\Tools\CampaignsTool;
use Mozex\Campaigns\Mcp\Tools\CheckAddressesTool;
use Mozex\Campaigns\Mcp\Tools\GetListHealthTool;
use Mozex\Campaigns\Mcp\Tools\GetSubscriberTool;
use Mozex\Campaigns\Mcp\Tools\ListSubscribersTool;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function listHealth(array $arguments = []): array
{
    return structuredContent(agent(Rights::Read)->tool(GetListHealthTool::class, $arguments)->assertOk()->assertHasNoErrors());
}

it('shows the health of a campaign\'s people, of lists\' and an audience\'s, and of everyone', function (): void {
    $readers = CampaignList::factory()->create(['key' => 'readers']);
    $members = CampaignList::factory()->create(['key' => 'members']);
    subscriberOn([$readers], ['email' => 'mia@company.io', 'locale' => 'fr']);
    subscriberOn([$readers, $members], ['email' => 'sam@company.io']);
    subscriberOn([$members], ['email' => 'jd@gmail.com']);
    Subscriber::factory()->create(['email' => 'ann@company.io']);
    Campaign::factory()->create(['key' => 'spring', 'status' => CampaignStatus::Draft, 'target_lists' => [$readers->id], 'audience' => ['filters' => ['locales' => ['fr']]]]);
    Campaign::factory()->create(['key' => 'empty', 'status' => CampaignStatus::Draft, 'target_lists' => []]);

    expect(listHealth())->targeted->toBe(4)->people->toBe(4)->last_check->toBeNull()
        ->due->toBe(['addresses' => 4, 'undeliverable' => 1, 'domains' => 2, 'unconfirmed' => 0])
        ->and(listHealth(['campaign' => 'spring'])['people'])->toBe(1)
        ->and(listHealth(['lists' => ['readers']])['people'])->toBe(2)
        ->and(listHealth(['lists' => ['readers', 'members']])['people'])->toBe(3)
        ->and(listHealth(['audience' => ['filters' => ['locales' => ['fr']]]])['people'])->toBe(1)
        ->and(listHealth(['lists' => ['members'], 'audience' => ['filters' => ['locales' => ['fr']]]])['people'])->toBe(0);

    $refused = fn (array $arguments, string $words) => agent(Rights::Read)->tool(GetListHealthTool::class, $arguments)->assertHasErrors([$words]);
    $refused(['campaign' => 'spring', 'lists' => ['readers']], 'lists');
    $refused(['lists' => ['nobody']], 'nobody');
    $refused(['campaign' => 'empty'], 'list');
    $refused(['audience' => ['locales' => ['fr']]], 'locales');
});

it('asks for a check of the people named, and shows where it stands', function (): void {
    $readers = CampaignList::factory()->create(['key' => 'readers']);
    subscriberOn([$readers], ['email' => 'mia@company.io']);
    subscriberOn([$readers], ['email' => 'jd@gmail.com']);
    Subscriber::factory()->create(['email' => 'ann@company.io']);
    resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);

    agent(Rights::Read)->tool(CheckAddressesTool::class)->assertNotRegistered();
    $answer = structuredContent(agent()->tool(CheckAddressesTool::class, ['lists' => ['readers']])->assertOk()->assertHasNoErrors());

    expect($answer['people'])->toBe(2)
        ->and($answer['check'])->toMatchArray(['status' => 'requested', 'scope' => 'list', 'error' => null])
        ->and(listHealth())->last_check->toBe($answer['check'])->last_request->toBe($answer['check']);

    agent()->tool(CheckAddressesTool::class)->assertHasErrors(['An address check is already requested']);

    Artisan::call('campaigns:check-addresses', ['--requested' => true]);

    expect(listHealth(['lists' => ['readers']]))
        ->by_verdict->toMatchArray(['unknown' => 1, 'undeliverable' => 1, 'unchecked' => 0])
        ->last_check->toMatchArray(['status' => 'finished', 'scope' => 'list', 'newly_undeliverable' => 1])
        ->and(listHealth()['by_verdict']['unchecked'])->toBe(1);

    // The daily run comes after it, and hides neither.
    $daily = AddressRun::factory()->create(['by_hand' => false]);
    expect(listHealth())->last_check->scope->toBe('everyone')->last_request->scope->toBe('list');
    $daily->delete();

    // An audience that can't be read asks for nothing.
    agent()->tool(CheckAddressesTool::class, ['audience' => ['saved_audience' => 'gone']])->assertHasErrors(['saved_audience']);
    expect(AddressRun::query()->count())->toBe(1);
});

it('refuses both in the command\'s words in an app that hasn\'t run the 1.1 migration, where everyone reads as unchecked', function (): void {
    withoutAddressStub();
    Subscriber::factory()->create(['email' => 'mia@company.io']);

    agent(Rights::Read)->tool(GetListHealthTool::class)->assertHasErrors(['The address checks need the 1.1 migration.']);
    agent()->tool(CheckAddressesTool::class)->assertHasErrors(['The address checks need the 1.1 migration.']);

    expect(structuredContent(agent(Rights::Read)->tool(GetSubscriberTool::class, ['email' => 'mia@company.io'])->assertOk())['address'])
        ->toBe(['verdict' => 'unchecked', 'reasons' => [], 'checked_at' => null, 'typo_of' => null, 'bounce_chance' => 8, 'validation' => null, 'proven_at' => null, 'proven_by' => null, 'failed_at' => null, 'failure_status' => null, 'real_person_at' => null])
        ->and(structuredContent(agent(Rights::Read)->tool(ListSubscribersTool::class)->assertOk())['subscribers'][0]['verdict'])->toBe('unchecked');
});

it('answers a list\'s health at its longest', function (string $character): void {
    $reasons = array_map(fn (int $n): string => str_pad("r{$n}_", 32, 'r'), range(1, ListHealth::REASONS + 10));

    foreach (range(1, ListHealth::DOMAINS + 1) as $n) {
        $domain = str_pad("d{$n}", 63, 'd').'.'.str_repeat('d', 63).'.'.str_repeat('d', 63).'.'.str_repeat('d', 60);
        Domain::factory()->dead()->create(['domain' => $domain, 'private_mx' => true, 'parked' => true, 'throwaway' => 'mail_server', 'typo_of' => str_repeat('t', 253)]);

        foreach (range(1, ListHealth::LEAST_PEOPLE) as $person) {
            Subscriber::factory()->create(['email' => "{$person}@{$domain}"])
                ->forceFill(['address_state' => 'warn', 'address_reasons' => $reasons, 'address_checked_at' => now()])->save();
        }
    }

    AddressRun::factory()->create(['error' => mb_substr(str_repeat($character, 500), 0, 500)]);
    $health = listHealth();

    expect($health['domains'])->toHaveCount(ListHealth::DOMAINS)
        ->and($health['by_reason'])->toHaveCount(ListHealth::REASONS)
        ->and(mb_strlen((string) json_encode($health, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))->toBeLessThan(CampaignsTool::RESULT_LIMIT / 2);
})->with('costly characters');

it('shows one person\'s verdict with its reasons, and a row\'s alone', function (): void {
    Domain::factory()->create(['domain' => 'gmal.com', 'state' => DomainState::AddressOnly, 'typo_of' => 'gmail.com']);
    $subscriber = Subscriber::factory()->create(['email' => 'info@gmal.com']);
    $subscriber->forceFill(['address_state' => 'warn', 'address_reasons' => ['role'], 'address_checked_at' => now(), 'proven_at' => now()->subMonths(2), 'proven_by' => 'opened', 'failed_at' => now()->subMonth(), 'failure_status' => '5.2.2'])->save();

    $person = structuredContent(agent(Rights::Read)->tool(GetSubscriberTool::class, ['email' => 'info@gmal.com'])->assertOk()->assertHasNoErrors());
    $row = structuredContent(agent(Rights::Read)->tool(ListSubscribersTool::class)->assertOk()->assertHasNoErrors())['subscribers'][0];

    expect($person['address'])->toBe([
        'verdict' => 'risky',
        'reasons' => ['role', 'failed', 'a_only', 'typo'],
        'checked_at' => $subscriber->refresh()->address_checked_at?->toIso8601String(),
        'typo_of' => 'gmail.com',
        'bounce_chance' => 39,
        'validation' => null,
        'proven_at' => $subscriber->proven_at?->toIso8601String(),
        'proven_by' => 'opened',
        'failed_at' => $subscriber->failed_at?->toIso8601String(),
        'failure_status' => '5.2.2',
        'real_person_at' => null,
    ])
        ->and($row['verdict'])->toBe('risky')
        ->and($row)->not->toHaveKey('address');
});
