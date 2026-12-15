<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * Where a run of the address check stands.
 */
enum AddressRunStatus: string
{
    /** Asked for, and waiting for the schedule's next look. */
    case Requested = 'requested';

    /** Asked for and never taken: the app's scheduler isn't running it. */
    case Unclaimed = 'unclaimed';

    case Running = 'running';

    case Finished = 'finished';

    /** It ended early, its row saying why. */
    case Failed = 'failed';

    /** It never said it ended: its process was killed, by a deploy say. */
    case Stopped = 'stopped';
}
