<?php

declare(strict_types=1);

namespace App\Runner;

enum QueueEndReason: string
{
    /** Every ticket is done or skipped. */
    case Finished = 'finished';

    /** The epics are made from the docs, and there are no tickets yet. */
    case EpicsMade = 'epics_made';

    /** Every ticket in the epic is done or skipped. */
    case EpicComplete = 'epic_complete';

    /** You pressed Pause. */
    case Paused = 'paused';

    /** A PR waits for you to look at it. */
    case ReadyForYou = 'ready_for_you';

    /** Three tickets in a row got stuck. */
    case TooManyStuck = 'too_many_stuck';

    /** There are tickets left, and none of them can start. */
    case Blocked = 'blocked';
}
