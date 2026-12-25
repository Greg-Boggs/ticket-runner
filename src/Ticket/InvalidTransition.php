<?php

declare(strict_types=1);

namespace App\Ticket;

final class InvalidTransition extends \LogicException
{
    public function __construct(TicketState $state, TicketEvent $event)
    {
        parent::__construct(\sprintf('A ticket that is "%s" cannot handle "%s".', $state->value, $event->value));
    }
}
