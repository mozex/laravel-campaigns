<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts;

use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\Addresses\ValidationFailed;
use SensitiveParameter;

/**
 * Asks a service about one address, usually for money, when a person has
 * approved it (validate_addresses). Name a class of the app's in
 * campaigns.addresses.validation.driver to use another service.
 *
 * An address is asked about once: whatever comes back is its answer. Throw
 * ValidationFailed instead of answering, and say which kind it is: "later"
 * only when the service took no question, since the address is then asked
 * about again. Word it without the address or the service's own text, since
 * it is reported and shown to agents; an address in it is taken out.
 */
interface AddressValidator
{
    /**
     * What it still needs before it can be asked, written to follow
     * "until": the setting and what it holds. Null when it is ready.
     */
    public function missingSetup(): ?string;

    /**
     * @throws ValidationFailed
     */
    public function validate(#[SensitiveParameter] string $email): ValidationAnswer;
}
