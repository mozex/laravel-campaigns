<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\Addresses\ValidationFailed;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\AddressValidator;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\ValidationFailure;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\MailgunValidator;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('campaigns.addresses.validation.driver', 'mailgun');
    config()->set('campaigns.drivers.mailgun.api_key', 'reading-key');
});

function chosenValidator(): AddressValidator
{
    return app(DriverManager::class)->validator() ?? throw new RuntimeException('No validator is set.');
}

function validationFailure(): ValidationFailed
{
    try {
        chosenValidator()->validate('jane@company.io');
    } catch (ValidationFailed $failed) {
        return $failed;
    }

    throw new RuntimeException('It answered.');
}

/**
 * Mailgun's documented answer.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function validationBody(array $changes = []): array
{
    return [
        'address' => 'jane@company.io',
        'is_disposable_address' => false,
        'is_role_address' => false,
        'reason' => [],
        'result' => 'deliverable',
        'risk' => 'low',
        ...$changes,
    ];
}

it('asks with the address in the body, in the driver\'s region, with the key that reads its logs', function (): void {
    config()->set('campaigns.drivers.mailgun.endpoint', 'api.eu.mailgun.net');
    Http::fake(['api.eu.mailgun.net/*' => Http::response(validationBody())]);

    expect(chosenValidator()->validate('jane@company.io'))->toEqual(new ValidationAnswer(AddressValidation::Deliverable));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.eu.mailgun.net/v4/address/validate?provider_lookup=true'
        && $request->isForm()
        && $request->data() === ['address' => 'jane@company.io']
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('api:reading-key')));
});

it('takes a key of its own, and keeps Mailgun from asking the mailbox\'s provider when told to', function (): void {
    config()->set('campaigns.addresses.validation.key', ' validation-key ');
    config()->set('campaigns.addresses.validation.provider_lookup', false);
    Http::fake(fn () => Http::response(validationBody(['result' => 'unknown', 'reason' => ['no_data'], 'risk' => 'unknown'])));

    expect(chosenValidator()->validate('jane@company.io'))->toEqual(new ValidationAnswer(AddressValidation::Unknown, ['no_data']));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '?provider_lookup=false')
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('api:validation-key')));
});

it('reads each result, with its reasons as keys that can hold no address', function (string $result, AddressValidation $expected): void {
    Http::fake(fn () => Http::response(validationBody([
        'result' => $result,
        'reason' => ['mailbox_does_not_exist', 'failed custom grammar check', 'No MX host found', 'did you mean jane@gmail.com?', 7],
        'did_you_mean' => 'jane@gmail.com',
    ])));

    $answer = chosenValidator()->validate('jane@company.io');

    expect($answer->result)->toBe($expected)
        ->and($answer->reasons)->toBe(['mailbox_does_not_exist', 'failed_custom_grammar_check', 'no_mx_host_found']);
})->with([
    ['deliverable', AddressValidation::Deliverable],
    ['undeliverable', AddressValidation::Undeliverable],
    ['do_not_send', AddressValidation::DoNotSend],
    ['catch_all', AddressValidation::CatchAll],
    ['unknown', AddressValidation::Unknown],
]);

it('says which failure may be asked again, and never quotes the address', function (int $status, ValidationFailure $failure, array $headers = []): void {
    Http::fake(fn () => Http::response(['message' => 'no jane@company.io here'], $status, $headers));

    $failed = validationFailure();

    expect($failed->failure)->toBe($failure)
        ->and($failed->getMessage())->toContain((string) $status)->not->toContain('jane')
        ->and($failed->getPrevious())->toBeNull();
})->with([
    'too many at once' => [429, ValidationFailure::Later],
    'no server to ask' => [503, ValidationFailure::Later],
    'a wrong key' => [401, ValidationFailure::Refused],
    'no plan for it' => [402, ValidationFailure::Refused],
    'a key that may not' => [403, ValidationFailure::Refused],
    'a redirect' => [302, ValidationFailure::Unclear, ['Location' => 'https://elsewhere.io']],
    'its own error' => [500, ValidationFailure::Unclear],
    'a gateway that gave up' => [504, ValidationFailure::Unclear],
    'a refused question' => [400, ValidationFailure::Unclear],
]);

it('counts an answer it can\'t read, and a connection that failed, as unclear', function (mixed $answer): void {
    Http::fake(fn () => $answer === null ? Http::failedConnection('cURL error 28 for jane@company.io') : Http::response($answer));

    $failed = validationFailure();

    expect($failed->failure)->toBe(ValidationFailure::Unclear)
        ->and($failed->getMessage())->not->toContain('jane')
        ->and($failed->getPrevious())->toBeNull();
})->with([
    'not JSON' => ['<html>jane@company.io</html>'],
    'no result' => [['address' => 'jane@company.io']],
    'a result it doesn\'t know' => [['result' => 'splendid', 'address' => 'jane@company.io']],
    'a lost connection' => [null],
]);

it('asks nothing without a key, and names the settings that hold one', function (): void {
    config()->set('campaigns.drivers.mailgun.api_key', ' ');

    expect(chosenValidator()->missingSetup())->toContain('campaigns.addresses.validation.key')->toContain('CAMPAIGNS_MAILGUN_API_KEY')
        ->and(validationFailure()->failure)->toBe(ValidationFailure::Refused);

    config()->set('campaigns.drivers.mailgun.api_key', 'reading-key');

    expect(chosenValidator()->missingSetup())->toBeNull();
});

it('builds the validator the config names, an app\'s own class among them', function (): void {
    $own = new class implements AddressValidator
    {
        public function missingSetup(): ?string
        {
            return null;
        }

        public function validate(string $email): ValidationAnswer
        {
            return new ValidationAnswer(AddressValidation::CatchAll);
        }
    };
    expect(chosenValidator())->toBeInstanceOf(MailgunValidator::class);

    config()->set('campaigns.addresses.validation.driver', $own::class);
    expect(chosenValidator())->toBeInstanceOf($own::class);

    foreach ([null, '', ' ', false] as $off) {
        config()->set('campaigns.addresses.validation.driver', $off);
        expect(app(DriverManager::class)->validator())->toBeNull();
    }

    foreach (['sendgrid', stdClass::class, 7] as $wrong) {
        config()->set('campaigns.addresses.validation.driver', $wrong);
        expect(fn () => app(DriverManager::class)->validator())->toThrow(CampaignsException::class, 'it is "mailgun", or a class implementing');
    }
});

it('asks nobody in an app\'s own tests, whatever its environment holds', function (): void {
    bootWithConfig(['campaigns.addresses.validation.driver' => 'mailgun']);

    expect(config('campaigns.addresses.validation.driver'))->toBeNull()
        ->and(config('campaigns.drivers.mailgun.api_key'))->toBeNull();
});

it('may ask again after a connection that was never made', function (string $message, ValidationFailure $failure): void {
    Http::fake(fn () => Http::failedConnection($message));

    expect(validationFailure()->failure)->toBe($failure);
})->with([
    'no such host' => ['cURL error 6: Could not resolve host: api.mailgun.net', ValidationFailure::Later],
    'nothing listens' => ['cURL error 7: Failed to connect', ValidationFailure::Later],
    'no secure connection' => ['cURL error 35: TLS connect error', ValidationFailure::Later],
    'a timeout' => ['cURL error 28: Operation timed out after 30001 milliseconds', ValidationFailure::Unclear],
    'cut off half way' => ['cURL error 56: Recv failure', ValidationFailure::Unclear],
]);
