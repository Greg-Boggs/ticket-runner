<?php

declare(strict_types=1);

namespace App\Ticket;

/**
 * Something that happened to a ticket, as confirmed by the app and not as claimed by an agent.
 */
enum TicketEvent: string
{
    case Started = 'started';

    /** You chose to start the project after its docs, so there is nothing to build here. */
    case BeganAfterDocs = 'began_after_docs';
    case PrOpened = 'pr_opened';
    case PrMissing = 'pr_missing';

    case TestsPassed = 'tests_passed';
    case TestsFailed = 'tests_failed';
    case NoTestsFound = 'no_tests_found';
    case TestsNeverFinished = 'tests_never_finished';

    /** The PR is for the docs, and it changes something else too. */
    case OtherFilesChanged = 'other_files_changed';

    case FixPushed = 'fix_pushed';
    case FixHadNoCommit = 'fix_had_no_commit';
    case FailureNotOurs = 'failure_not_ours';

    case ReviewFoundNothing = 'review_found_nothing';
    case ReviewFoundProblems = 'review_found_problems';
    case FindingsAnswered = 'findings_answered';

    /** The docs are done, and an agent split the project into epics. */
    case EpicsWritten = 'epics_written';
    case TicketsWritten = 'tickets_written';

    /** The project is complete, and an agent wrote its summary. */
    case ReportWritten = 'report_written';

    case Merged = 'merged';
    case HeadMoved = 'head_moved';
    case Conflicted = 'conflicted';
    case MergeRefused = 'merge_refused';

    case AgentAskedQuestion = 'agent_asked_question';
    case AgentTimedOut = 'agent_timed_out';
    case AgentFailed = 'agent_failed';

    /** A usage limit was due to reset, but the agent did not carry on. */
    case AgentStayedLimited = 'agent_stayed_limited';

    case YouApproved = 'you_approved';
    case YouSentNotes = 'you_sent_notes';
    case YouRetried = 'you_retried';
    case YouSkipped = 'you_skipped';
    case YouFinishedByHand = 'you_finished_by_hand';
}
