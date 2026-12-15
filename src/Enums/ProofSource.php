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

    /** The app's other mail (a sign-in link, a receipt) was delivered to it (campaigns:read-deliveries). */
    case AppMail = 'app_mail';

    /** The app's record showed it (a confirmed address, a used password reset), through its list source. */
    case AppRecord = 'app_record';

    /** An import said another service delivered to it. */
    case Import = 'import';

    /**
     * An import said an email to it was opened or clicked at another
     * service, which can't tell a machine's open from a person's.
     */
    case ImportEngaged = 'import_engaged';
}
