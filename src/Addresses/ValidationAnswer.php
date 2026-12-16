<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\AddressValidation;

/**
 * What a validation service said about one address: its result, with its
 * reasons as short keys. A reason that is no key is left out, since it may
 * quote the address.
 */
readonly class ValidationAnswer
{
    /**
     * The reason beside "unknown" for an address the service was asked about
     * and never answered for.
     */
    public const NO_ANSWER = 'no_answer';

    protected const MOST_REASONS = 10;

    /** @var list<string> */
    public array $reasons;

    /**
     * @param  array<array-key, mixed>  $reasons  as AddressFinding::REASON has a key
     */
    public function __construct(public AddressValidation $result, array $reasons = [])
    {
        $keys = array_filter($reasons, fn (mixed $reason): bool => is_string($reason) && preg_match(AddressFinding::REASON, $reason) === 1);
        $this->reasons = array_slice(array_values(array_unique($keys)), 0, static::MOST_REASONS);
    }
}
