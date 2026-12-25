<?php

declare(strict_types=1);

namespace App\Runner;

use App\Storage\TicketStore;
use App\Ticket\TicketMachine;
use App\Ticket\TicketRules;
use App\Ticket\TicketState;

/**
 * Works on one ticket until it needs you, or until there is nothing left to do.
 *
 * It asks a step what happened, asks the rules what that means, saves the answer, and repeats.
 */
final readonly class TicketRunner
{
    public function __construct(
        private TicketStore $tickets,
        private TicketMachine $machine,
        private BuildStep $build,
        private TestStep $tests,
        private FixTestsStep $fixTests,
        private ReviewStep $review,
        private FixReviewStep $fixReview,
    ) {
    }

    /**
     * @param callable(Ticket): void $onChange called after every saved change
     */
    public function run(int $ticketId, callable $onChange): Ticket
    {
        $ticket = $this->tickets->get($ticketId);
        while (null !== $happening = $this->next($ticket)) {
            $step = $this->machine->next($ticket->progress, $happening->event, new TicketRules(stopAtEachPr: true, allowNoTests: $ticket->allowNoTests));
            $ticket = $this->tickets->advance($ticket, $step->progress, $happening);
            $onChange($ticket);
        }

        return $ticket;
    }

    private function next(Ticket $ticket): ?Happening
    {
        return match ($ticket->progress->state) {
            TicketState::Waiting => $this->build->begin($ticket),
            TicketState::Building => $this->build->build($ticket),
            TicketState::Testing => $this->tests->wait($ticket),
            TicketState::FixingTests => $this->fixTests->fix($ticket),
            TicketState::Reviewing => $this->review->review($ticket),
            TicketState::FixingReview => $this->fixReview->fix($ticket),
            // Merging comes with its own ticket.
            default => null,
        };
    }
}
