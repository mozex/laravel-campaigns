<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Checks;

use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Contracts\AddressCheck;

/**
 * A name people type into a form to try it, with or without a number after
 * it (test, test123, asdf).
 */
class TestName implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        return preg_match('/\A(?:test(?:ing|er|user|mail|email|account)?|asdf|example|sample|demo|dummy|fake)\d*\z/', str_replace(['.', '-', '_'], '', $address->name())) === 1
            ? AddressFinding::warn('test_name')
            : AddressFinding::pass();
    }
}
