<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * What DNS says about a domain's mail.
 */
enum DomainState: string
{
    /** It has a mail server that can be reached. */
    case Mail = 'mail';

    /** It names no mail server, only an address mail may be tried at. */
    case AddressOnly = 'a_only';

    /** It takes no mail: two definite answers at least 20 hours apart said so. */
    case Dead = 'dead';

    /** One definite answer said it takes no mail, waiting for a second. */
    case DeadOnce = 'dead_once';

    /** A name kept for documentation, tests or private networks, never looked up. */
    case Reserved = 'reserved';

    /** Never looked up, or no lookup could tell. */
    case Unknown = 'unknown';

    /**
     * Whether a lookup told it, so a later one that can't tell leaves it.
     */
    public function isDefinite(): bool
    {
        return $this !== self::Unknown;
    }
}
