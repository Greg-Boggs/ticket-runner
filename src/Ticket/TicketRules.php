<?php

declare(strict_types=1);

namespace App\Ticket;

/**
 * The project's settings that change what happens next.
 */
final readonly class TicketRules
{
    public function __construct(
        public bool $stopAtEachPr,
        public bool $allowNoTests = false,
        public int $maxTestFixes = 3,
        public int $maxConflictFixes = 2,
    ) {
    }
}
