<?php

declare(strict_types=1);

namespace App\Ticket;

enum StuckReason: string
{
    case PrMissing = 'pr_missing';
    case NoTests = 'no_tests';
    case NotOnlyDocs = 'not_only_docs';
    case TestsNeverFinished = 'tests_never_finished';
    case TestsKeepFailing = 'tests_keep_failing';
    case FailureNotOurs = 'failure_not_ours';
    case ConflictKeepsReturning = 'conflict_keeps_returning';
    case MergeRefused = 'merge_refused';
    case AgentAskedQuestion = 'agent_asked_question';
    case AgentTimedOut = 'agent_timed_out';
    case AgentFailed = 'agent_failed';
    case UsageLimit = 'usage_limit';
}
