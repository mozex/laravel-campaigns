<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * How likely an email to an address is to arrive, as far as anyone can know
 * without sending one. Worked out from the facts kept about the address and
 * its domain each time it is asked for (Addresses\Verdicts), never stored.
 */
enum AddressVerdict: string
{
    /** Mail reached it not long ago. */
    case Proven = 'proven';

    /** A real person stands behind it, though nothing shows mail reached it. */
    case Likely = 'likely';

    /** Nothing for it or against it. */
    case Unknown = 'unknown';

    /** Something about it or its domain goes with bounces. */
    case Risky = 'risky';

    /** No mail can reach it. */
    case Undeliverable = 'undeliverable';

    /** No check has read it yet. */
    case Unchecked = 'unchecked';
}
