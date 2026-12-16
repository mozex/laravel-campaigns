<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures;

use Closure;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\Contracts\AddressValidator;
use Mozex\Campaigns\Enums\AddressValidation;

/**
 * An app's own validation service: each address answered by the script, or
 * found deliverable, and every one asked about written down.
 */
class ScriptedValidator implements AddressValidator
{
    /** @var list<string> */
    public static array $asked = [];

    /** @var ?Closure(string): (AddressValidation|ValidationAnswer) */
    public static ?Closure $script = null;

    public static ?string $missing = null;

    /**
     * @param  ?Closure(string): (AddressValidation|ValidationAnswer)  $script
     */
    public static function answers(?Closure $script = null): void
    {
        static::$asked = [];
        static::$script = $script;
        static::$missing = null;
        config()->set('campaigns.addresses.validation.driver', static::class);
    }

    public function missingSetup(): ?string
    {
        return static::$missing;
    }

    public function validate(string $email): ValidationAnswer
    {
        static::$asked[] = $email;
        $answer = static::$script === null ? AddressValidation::Deliverable : (static::$script)($email);

        return $answer instanceof ValidationAnswer ? $answer : new ValidationAnswer($answer);
    }
}
