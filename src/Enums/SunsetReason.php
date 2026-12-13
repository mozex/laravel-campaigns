<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * Why a silent address is no longer mailed. One both reach counts as time,
 * so switching the count on only adds people.
 */
enum SunsetReason: string
{
    /** Silent for campaigns.engagement.sunset_months. */
    case Time = 'time';

    /** Silent, and campaigns.engagement.sunset_emails emails ignored since its last engagement. */
    case IgnoredEmails = 'ignored_emails';
}
