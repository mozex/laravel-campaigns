<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * What the address checks read from an address's own text: the worst answer
 * among them.
 */
enum AddressState: string
{
    /** Nothing in it says it can't be reached. */
    case Pass = 'pass';

    /** Something that went with bounces on real lists, but real people use too. */
    case Warn = 'warn';

    /** No mailbox can have it. */
    case Fail = 'fail';
}
