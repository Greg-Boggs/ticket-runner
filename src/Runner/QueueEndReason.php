<?php

declare(strict_types=1);

namespace App\Runner;

enum QueueEndReason: string
{
    /** Every ticket is done or skipped. */
    case Finished = 'finished';

    /** A PR waits for you to look at it. */
    case ReadyForYou = 'ready_for_you';

    /** A ticket just got stuck. */
    case Stuck = 'stuck';

    /** There are tickets left, and none of them can start. */
    case Blocked = 'blocked';
}
