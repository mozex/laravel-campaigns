<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Checks;

use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\Enums\MailboxProvider;

/**
 * What Yahoo's and AOL's sign-up forms ask of a name: it starts with a
 * letter, ends with a letter or digit, and holds letters, digits, at most
 * one dot, and underscores, never two marks in a row. Only a warning, since
 * a form's rule today doesn't prove every older mailbox followed it.
 *
 * On their own domains only, never a business domain on their servers, nor
 * Yahoo Japan, another company with names of its own. Yahoo's disposable
 * addresses add "-keyword" to a base name, so what follows a dash is left
 * out.
 */
class ProviderName implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        if ($address->provider() !== MailboxProvider::Yahoo || $address->domain === 'yahoo.co.jp') {
            return AddressFinding::pass();
        }

        $name = explode('-', $address->name(), 2)[0];

        return preg_match('/\A[a-z](?:[._]?[a-z0-9])*\z/', $name) === 1 && substr_count($name, '.') <= 1
            ? AddressFinding::pass()
            : AddressFinding::warn('provider_name');
    }
}
