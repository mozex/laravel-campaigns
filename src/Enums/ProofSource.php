<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * What last showed that mail reached an address (a subscriber's proven_by).
 */
enum ProofSource: string
{
    /** The sending service delivered a campaign email to it. */
    case Delivered = 'delivered';

    /** A person opened a campaign email to it. */
    case Opened = 'opened';

    /** A person clicked a link in a campaign email to it. */
    case Clicked = 'clicked';

    /** The double opt-in email to it was confirmed. */
    case Confirmed = 'confirmed';
}
