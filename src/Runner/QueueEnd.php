<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * Why the queue stopped.
 */
final readonly class QueueEnd
{
    /**
     * @param list<string> $problems what keeps the tickets that are left from starting, one sentence or more for each
     */
    public function __construct(
        public QueueEndReason $reason,
        public ?Ticket $ticket = null,
        public array $problems = [],
    ) {
    }
}
