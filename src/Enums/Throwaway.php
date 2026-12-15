<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * How a domain was found to hand out throwaway addresses.
 */
enum Throwaway: string
{
    /** It, or a domain above it, is on the list. */
    case Listed = 'listed';

    /** Its mail server is one that listed domains use. */
    case MailServer = 'mail_server';

    /** The app denies it (campaigns.addresses.deny_domains). */
    case Denied = 'denied';
}
