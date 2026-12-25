<?php

declare(strict_types=1);

namespace App\Ticket;

enum TicketState: string
{
    case Waiting = 'waiting';
    case Building = 'building';
    case Testing = 'testing';
    case FixingTests = 'fixing_tests';
    case Reviewing = 'reviewing';
    case FixingReview = 'fixing_review';
    case ReadyForYou = 'ready_for_you';
    case Merging = 'merging';
    case FixingConflict = 'fixing_conflict';
    case Stuck = 'stuck';
    case Done = 'done';
    case Skipped = 'skipped';
}
