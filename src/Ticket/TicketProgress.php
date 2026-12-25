<?php

declare(strict_types=1);

namespace App\Ticket;

/**
 * Everything the rules need to know about a ticket to decide what comes next.
 */
final readonly class TicketProgress
{
    public function __construct(
        public TicketState $state = TicketState::Waiting,
        public bool $reviewed = false,
        public int $testFixes = 0,
        public int $conflictFixes = 0,
        public ?StuckReason $stuckReason = null,
        public ?TicketState $stuckIn = null,
    ) {
        if ((TicketState::Stuck === $state) !== (null !== $stuckReason && null !== $stuckIn)) {
            throw new \InvalidArgumentException('A ticket has a stuck reason and place exactly when it is stuck.');
        }
    }
}
