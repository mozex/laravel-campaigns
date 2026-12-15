<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * Where a block by filter stands (Models\BlockBatch::status()).
 */
enum BlockBatchStatus: string
{
    /** Its job is still blocking, a chunk at a time. */
    case Blocking = 'blocking';

    /** It blocked everyone it was about. */
    case Blocked = 'blocked';

    /** Its job stopped with an error before it ended; error says why. */
    case Stopped = 'stopped';

    /** Its undo is still unblocking. */
    case Undoing = 'undoing';

    /** Its undo unblocked everyone it still held. */
    case Undone = 'undone';
}
