<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts;

use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;

/**
 * One rule about an address's own text, such as its mailbox provider's rule
 * for names. List a check of the app's under a name of its own in
 * campaigns.addresses.checks, beside the package's; null there drops one.
 *
 * It is asked once per address and its answer kept, so it must answer from
 * the address alone, quickly: no lookup, no request, no query. Answer fail
 * only where no mailbox can have the address, since that leaves the person
 * out of every campaign; warn for a sign that is often wrong; and unknown
 * where it can't tell, which never counts against anyone.
 */
interface AddressCheck
{
    public function check(Address $address): AddressFinding;
}
