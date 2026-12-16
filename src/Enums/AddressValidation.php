<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * What a paid validation service said about an address (the subscriber's
 * validation).
 */
enum AddressValidation: string
{
    /** The service found the mailbox. */
    case Deliverable = 'deliverable';

    /** The service says no mail can reach it. */
    case Undeliverable = 'undeliverable';

    /** It may take mail, but the service warns against writing to it: a spam trap or a throwaway address, say. */
    case DoNotSend = 'do_not_send';

    /** Its server takes mail for any name, so nobody can tell whether the mailbox exists. */
    case CatchAll = 'catch_all';

    /** The service couldn't tell, or was asked and never answered. */
    case Unknown = 'unknown';
}
