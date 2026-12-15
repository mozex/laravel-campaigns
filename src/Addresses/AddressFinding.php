<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use InvalidArgumentException;
use Mozex\Campaigns\Enums\AddressState;

/**
 * One address check's answer: pass, warn or fail with the reason, or
 * couldn't tell (no state), which never counts against the address. The
 * reason is a short key kept with the address and shown beside its verdict,
 * so it must never hold a part of the address.
 */
readonly class AddressFinding
{
    /**
     * What a reason's key may hold.
     */
    public const REASON = '/\A[a-z][a-z0-9_]{0,31}\z/';

    protected function __construct(
        public ?AddressState $state,
        public ?string $reason = null,
    ) {}

    public static function pass(): self
    {
        return new self(AddressState::Pass);
    }

    public static function warn(string $reason): self
    {
        return new self(AddressState::Warn, static::reason($reason));
    }

    public static function fail(string $reason): self
    {
        return new self(AddressState::Fail, static::reason($reason));
    }

    public static function unknown(): self
    {
        return new self(null);
    }

    protected static function reason(string $reason): string
    {
        if (preg_match(static::REASON, $reason) !== 1) {
            throw new InvalidArgumentException('An address check\'s reason is a key of lower-case letters, digits and underscores, starting with a letter, at most 32 characters.');
        }

        return $reason;
    }
}
