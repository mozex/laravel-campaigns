<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * Where an approval to ask a validation service stands
 * (Models\ValidationRun::status()).
 */
enum ValidationRunStatus: string
{
    /** The schedule is asking, or is about to. */
    case Asking = 'asking';

    /** It asked about everyone it could. */
    case Finished = 'finished';

    /** It ended early, the service refusing or not answering; error says why. */
    case Stopped = 'stopped';

    /** A person cancelled the rest. */
    case Cancelled = 'cancelled';
}
