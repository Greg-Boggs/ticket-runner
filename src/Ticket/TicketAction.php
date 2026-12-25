<?php

declare(strict_types=1);

namespace App\Ticket;

/**
 * What the runner has to do on entering a state.
 */
enum TicketAction: string
{
    case StartBuild = 'start_build';
    case WaitForTests = 'wait_for_tests';
    case SendTestLogs = 'send_test_logs';
    case StartReview = 'start_review';
    case SendFindings = 'send_findings';
    case StopForYou = 'stop_for_you';
    case Merge = 'merge';
    case SendConflict = 'send_conflict';
    case AskForHelp = 'ask_for_help';
    case CleanUp = 'clean_up';
    case Nothing = 'nothing';
}
