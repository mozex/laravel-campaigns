<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Checks;

use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\Support\EmailAddress;

/**
 * An address no mail server takes: one sign-ups would refuse, stored by
 * code that didn't check it, or one whose domain is an IP address, with or
 * without brackets, which nobody's mailbox has.
 */
class Syntax implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        return match (true) {
            preg_match('/\A(?:\[.*|[\d.]+)\z/', $address->domain) === 1 => AddressFinding::fail('ip_domain'),
            EmailAddress::normalize($address->email) === null => AddressFinding::fail('malformed'),
            default => AddressFinding::pass(),
        };
    }
}
