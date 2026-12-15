<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * The order a campaign's emails go in (Sending\OrderPlan works it out).
 */
enum SendOrder: string
{
    /**
     * The people mail has reached lately first, then those a real person
     * is known to be behind, with everyone else spread evenly through the
     * rest of the campaign after its first day.
     */
    case Verified = 'verified';

    /**
     * The engaged first, then the active, then the silent, the mailbox
     * providers taking turns within each: every campaign's order before
     * 1.2.
     */
    case Engagement = 'engagement';
}
