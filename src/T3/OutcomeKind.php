<?php

declare(strict_types=1);

namespace App\T3;

enum OutcomeKind: string
{
    /** The agent finished and returned a result in the right format. */
    case Completed = 'completed';

    /** The agent finished, but its result is missing or in the wrong format. */
    case BadResult = 'bad_result';

    /** The agent asked a question and is waiting. */
    case AskedQuestion = 'asked_question';

    /** The agent's run failed. */
    case Failed = 'failed';

    /** The run failed on a usage limit. T3 resumes it after the reset, if it is set to. */
    case UsageLimit = 'usage_limit';

    /** T3 turned the request down and started nothing. */
    case Refused = 'refused';

    /** The time limit passed. The agent may still be working. */
    case TimedOut = 'timed_out';

    /** Contact was lost or T3 said something unexpected. The agent may still be working, so look before acting. */
    case Unknown = 'unknown';
}
