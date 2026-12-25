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

    /**
     * Whether nothing more will ever happen to the ticket. A stuck one still waits for you.
     */
    public function isOver(): bool
    {
        return self::Done === $this || self::Skipped === $this;
    }

    /**
     * Whether nothing more happens to the ticket unless the runner is on.
     */
    public function needsRunner(): bool
    {
        return match ($this) {
            self::Waiting, self::ReadyForYou, self::Stuck, self::Done, self::Skipped => false,
            default => true,
        };
    }
}
