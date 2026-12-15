<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * Why a domain is dead, reserved or unknown.
 */
enum DomainReason: string
{
    /** Neither a mail server nor an address. */
    case NoRecords = 'no_records';

    /** The resolver said the name doesn't exist. */
    case NoSuchDomain = 'nxdomain';

    /** It says itself that it takes no mail (RFC 7505). */
    case NullMx = 'null_mx';

    /** None of its mail servers has an address. */
    case MxNowhere = 'mx_nowhere';

    /** Its mail servers' only addresses are the sender's own machine. */
    case MxLoopback = 'mx_loopback';

    /** The resolver couldn't tell. */
    case CouldNotTell = 'servfail';

    /** A name RFC 2606, RFC 6761 or IANA keeps from being registered. */
    case Reserved = 'reserved';
}
