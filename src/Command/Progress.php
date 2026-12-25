<?php

declare(strict_types=1);

namespace App\Command;

use App\Runner\AgentPaused;
use App\Runner\Ticket;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Prints a line for everything that happens to a ticket.
 */
final readonly class Progress
{
    public function __construct(private ClockInterface $clock, private EventDispatcherInterface $events)
    {
    }

    /**
     * @return callable(Ticket): void to call when a ticket has changed
     */
    public function to(SymfonyStyle $io): callable
    {
        $this->events->addListener(AgentPaused::class, function (AgentPaused $pause) use ($io): void {
            $now = $this->clock->now();
            $io->writeln(\sprintf(
                '%s  #%d is waiting for a usage limit%s',
                $now->format('H:i:s'),
                $pause->ticket->number,
                null === $pause->resetsAt ? '' : ' until '.$pause->resetsAt->setTimezone($now->getTimezone())->format('D H:i'),
            ));
        });

        return function (Ticket $ticket) use ($io): void {
            $io->writeln(\sprintf('%s  #%d is %s', $this->clock->now()->format('H:i:s'), $ticket->number, str_replace('_', ' ', $ticket->progress->state->value)));
        };
    }
}
