<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Checks;

use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Contracts\AddressCheck;

/**
 * Google's own rule for a Gmail name: 6 to 30 letters and digits, dots not
 * counted. It gives out no other, so an address outside it is nobody's. A
 * name of exactly 6 bounces more often than a longer one, but most are
 * real, so it only warns.
 *
 * Gmail and Googlemail only: a business domain Google hosts names its
 * mailboxes as it likes. A "+tag" is dropped first, with a dot left before
 * it, which Gmail ignores like any other.
 */
class GmailName implements AddressCheck
{
    protected const MIN = 6;

    protected const MAX = 30;

    public function check(Address $address): AddressFinding
    {
        if (! $address->isGmail()) {
            return AddressFinding::pass();
        }

        $name = str_replace('.', '', $address->name());

        return match (true) {
            preg_match('/\A[a-z0-9]{'.static::MIN.','.static::MAX.'}\z/', $name) !== 1 => AddressFinding::fail('gmail_name'),
            strlen($name) === static::MIN => AddressFinding::warn('short_name'),
            default => AddressFinding::pass(),
        };
    }
}
