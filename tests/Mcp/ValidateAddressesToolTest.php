<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\ValidationFailed;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Enums\ValidationFailure;
use Mozex\Campaigns\Mcp\Tools\GetSubscriberTool;
use Mozex\Campaigns\Mcp\Tools\OverviewTool;
use Mozex\Campaigns\Mcp\Tools\ValidateAddressesTool;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Tests\Fixtures\ScriptedValidator;

beforeEach(function (): void {
    ScriptedValidator::answers(fn (string $email): AddressValidation => AddressValidation::Undeliverable);
    Domain::factory()->create(['domain' => 'mail.io']);
    $list = CampaignList::factory()->create(['key' => 'old-shop']);

    foreach (['ann@mail.io', 'bob@mail.io', 'not-read@mail.io'] as $email) {
        $subscriber = subscriberOn([$list], ['email' => $email]);
        $email === 'not-read@mail.io' || $subscriber->forceFill(['address_checksum' => Address::parse($email)->checksum(), 'address_checked_at' => now()])->save();
    }
});

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function validateTool(array $arguments = ['lists' => ['old-shop']]): array
{
    return structuredContent(agent()->tool(ValidateAddressesTool::class, $arguments)->assertOk()->assertHasNoErrors());
}

it('asks after a dry run of the approved count and cost, and shows how far it got', function (): void {
    agent(Rights::Read)->tool(ValidateAddressesTool::class)->assertNotRegistered();

    expect(validateTool())->toMatchArray(['dry_run' => true, 'people' => 2, 'by_verdict' => ['unknown' => 2, 'risky' => 0], 'cost' => 0.02, 'unchecked' => 1, 'last_run' => null, 'notes' => []]);

    $tool = fn (array $arguments) => agent()->tool(ValidateAddressesTool::class, ['lists' => ['old-shop'], ...$arguments]);
    $tool(['dry_run' => false])->assertHasErrors(['people']);
    $tool(['dry_run' => false, 'people' => 3])->assertHasErrors(['not the 3 approved']);

    $run = validateTool(['lists' => ['old-shop'], 'dry_run' => false, 'people' => 2]);

    expect($run)->toMatchArray(['dry_run' => false, 'people' => 2, 'cost' => 0.02])
        ->and($run['run'])->toMatchArray(['status' => 'asking', 'people' => 2, 'asked' => 0, 'by' => 'laptop', 'error' => null])
        ->and(ScriptedValidator::$asked)->toBe([])
        ->and(validateTool()['notes'][0])->toContain('is still asking');

    $tool(['dry_run' => false, 'people' => 2])->assertHasErrors(['is still asking: 0 of its 2 people']);

    $this->travel(16)->minutes();
    expect(validateTool()['notes'][0])->toContain('scheduler isn\'t running');

    Artisan::call('campaigns:validate-addresses');

    expect(validateTool())->people->toBe(0)->answers->toMatchArray(['undeliverable' => 2])->last_run->toMatchArray(['status' => 'finished', 'asked' => 2])
        ->and(structuredContent(agent()->tool(GetSubscriberTool::class, ['email' => 'ann@mail.io']))['address'])
        ->toMatchArray(['verdict' => 'risky', 'reasons' => ['validation'], 'bounce_chance' => 50, 'validation' => ['result' => 'undeliverable', 'reasons' => [], 'at' => now()->toIso8601String()]])
        ->and(structuredContent(agent()->tool(GetSubscriberTool::class, ['email' => 'not-read@mail.io']))['address']['validation'])->toBeNull();
});

it('cancels a run by its id', function (): void {
    $run = validateTool(['lists' => ['old-shop'], 'dry_run' => false, 'people' => 2])['run'];

    agent()->tool(ValidateAddressesTool::class, ['cancel' => 999])->assertHasErrors(['No validation run has that id']);
    agent()->tool(ValidateAddressesTool::class, ['cancel' => $run['id'], 'lists' => ['old-shop']])->assertHasErrors(['cancel']);

    expect(validateTool(['cancel' => $run['id'], 'dry_run' => true]))->run->toMatchArray(['status' => 'cancelled', 'asked' => 0])->notes->toBe(['Cancelled. What it asked is paid for, and its answers are kept.'])
        ->and(validateTool(['cancel' => $run['id']])['notes'])->toBe(['It had ended already.']);

    Artisan::call('campaigns:validate-addresses');

    expect(ScriptedValidator::$asked)->toBe([])->and(validateTool()['people'])->toBe(2);
});

it('says in the overview what a validation would add, lacks, or stopped on, once the first check has run', function (): void {
    $notes = fn (): array => array_values(array_filter(
        structuredContent(agent()->tool(OverviewTool::class))['sending']['notes'],
        fn (string $note): bool => str_contains($note, 'validat'),
    ));
    config()->set('campaigns.addresses.validation.driver', null);
    expect($notes())->toBe([]);

    AddressRun::factory()->create();
    expect($notes())->toHaveCount(1)->and($notes()[0])->toStartWith('No paid validation of addresses is set')->toEndWith('/getting-started/optional-extras.');

    ScriptedValidator::answers();
    expect($notes())->toBe([]);

    ScriptedValidator::$missing = 'campaigns.our.key holds one';
    expect($notes()[0])->toContain('can\'t be asked until campaigns.our.key holds one.');

    config()->set('campaigns.addresses.validation.driver', 'sendgrid');
    expect($notes()[0])->toContain('names "sendgrid"');

    ScriptedValidator::answers(fn (string $email) => throw new ValidationFailed(ValidationFailure::Refused, 'The key may not.'));
    validateTool(['lists' => ['old-shop'], 'dry_run' => false, 'people' => 2]);
    Artisan::call('campaigns:validate-addresses');
    expect($notes()[0])->toBe('A paid validation of addresses stopped before it had asked about everyone approved. The key may not.');

    withoutOrderStub();
    expect($notes())->toBe([]);
});

it('refuses while no service is set, and before the 1.2 migration', function (): void {
    config()->set('campaigns.addresses.validation.driver', null);
    agent()->tool(ValidateAddressesTool::class)->assertHasErrors(['No validation service is set']);

    ScriptedValidator::answers();
    withoutOrderStub();
    agent()->tool(ValidateAddressesTool::class)->assertHasErrors(['needs the 1.2 migration']);
    agent()->tool(ValidateAddressesTool::class, ['cancel' => 1])->assertHasErrors(['No validation run has that id']);
    expect(structuredContent(agent()->tool(GetSubscriberTool::class, ['email' => 'ann@mail.io']))['address']['validation'])->toBeNull();
});
