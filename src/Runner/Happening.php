<?php

declare(strict_types=1);

namespace App\Runner;

use App\Ticket\TicketEvent;

/**
 * An event together with what to remember about it. Null means nothing new was learned.
 */
final readonly class Happening
{
    public function __construct(
        public TicketEvent $event,
        public string $detail = '',
        public ?int $prNumber = null,
        public ?string $buildThread = null,
        public ?string $testedCommit = null,
    ) {
    }
}
