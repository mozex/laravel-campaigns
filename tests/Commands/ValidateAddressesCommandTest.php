<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Mozex\Campaigns\Actions\ValidateAddressesAction;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\ValidationFailed;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\ValidationFailure;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Tests\Fixtures\ScriptedValidator;

/**
 * @return array{0: int, 1: string}
 */
function validateNow(): array
{
    return [Artisan::call('campaigns:validate-addresses'), str_replace("\r\n", "\n", Artisan::output())];
}

beforeEach(function (): void {
    ScriptedValidator::answers();
    Domain::factory()->create(['domain' => 'mail.io']);
    Subscriber::factory()->create(['email' => 'mia@mail.io'])->forceFill(['address_checksum' => Address::parse('mia@mail.io')->checksum(), 'address_checked_at' => now()])->save();
});

it('asks about whom a person approved, printing how many and never whom', function (): void {
    expect(validateNow())->toBe([0, "Nothing to ask now.\n"]);

    $run = app(ValidateAddressesAction::class)->execute(AddressScope::everyone(), 1);

    expect(validateNow())->toBe([0, "Run {$run->id}: asked about 1 people, 1 of 1 so far (finished).\n"])
        ->and(ScriptedValidator::$asked)->toBe(['mia@mail.io'])
        ->and(validateNow())->toBe([0, "Nothing to ask now.\n"]);
});

it('says why a run stopped, once', function (): void {
    Exceptions::fake();
    app(ValidateAddressesAction::class)->execute(AddressScope::everyone(), 1);
    ScriptedValidator::answers(fn (string $email) => throw new ValidationFailed(ValidationFailure::Refused, 'The key may not.'));

    [$status, $output] = validateNow();

    expect($status)->toBe(1)->and($output)->toContain('The key may not.')
        ->and(validateNow())->toBe([0, "Nothing to ask now.\n"]);
    Exceptions::assertReportedCount(1);
});

it('asks nothing while no service is set or the app hasn\'t migrated, and names a wrong one', function (): void {
    Exceptions::fake();
    config()->set('campaigns.addresses.validation.driver', 'sendgrid');
    expect(validateNow())->toMatchArray([0 => 1])->and(validateNow()[1])->toContain('names "sendgrid"');
    Exceptions::assertReported(CampaignsException::class);

    config()->set('campaigns.addresses.validation.driver', null);
    expect(validateNow()[0])->toBe(0)->and(validateNow()[1])->toContain('No validation service is set');

    ScriptedValidator::answers();
    withoutOrderStub();
    expect(validateNow()[0])->toBe(0)->and(validateNow()[1])->toContain('needs the 1.2 migration');
});
