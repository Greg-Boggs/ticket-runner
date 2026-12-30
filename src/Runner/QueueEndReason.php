<?php

declare(strict_types=1);

namespace App\Runner;

enum QueueEndReason: string
{
    /** Every ticket is done or skipped. */
    case Finished = 'finished';

    /** Every ticket in the epic is done or skipped. */
    case EpicComplete = 'epic_complete';

    /** The requested epics or tickets exist on GitHub. */
    case PlanningComplete = 'planning_complete';

    /** You pressed Pause. */
    case Paused = 'paused';

    /** A PR waits for you to look at it. */
    case ReadyForYou = 'ready_for_you';

    /** A ticket is stuck, and nothing else happens until you decide on it. */
    case Stuck = 'stuck';

    /** There are tickets left, and none of them can start. */
    case Blocked = 'blocked';
}
