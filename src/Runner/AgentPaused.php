<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * Dispatched when an agent hits a usage limit and the app starts to wait. Null means that nobody said when it resets.
 */
final readonly class AgentPaused
{
    public function __construct(
        public Ticket $ticket,
        public ?\DateTimeImmutable $resetsAt,
    ) {
    }
}
