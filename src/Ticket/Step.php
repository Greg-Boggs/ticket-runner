<?php

declare(strict_types=1);

namespace App\Ticket;

final readonly class Step
{
    public function __construct(
        public TicketProgress $progress,
        public TicketAction $action,
    ) {
    }
}
