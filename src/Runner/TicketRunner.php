<?php

declare(strict_types=1);

namespace App\Runner;

use App\Go\Orders;
use App\Go\StopAt;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;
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
        private MergeStep $merge,
        private FixConflictStep $fixConflict,
    ) {
    }

    /**
     * @param callable(Ticket): void $onChange called after every saved change
     * @param bool                   $approved you want the PR merged if it is ready for you now
     */
    public function run(int $ticketId, callable $onChange, Orders $orders, bool $approved = false): Ticket
    {
        $ticket = $this->tickets->get($ticketId);
        // One approval is for the PR as it is now. If it changes on the way, it comes back to you.
        $answer = $approved && TicketState::ReadyForYou === $ticket->progress->state ? new Happening(TicketEvent::YouApproved) : null;
        while ($orders->mayGoOn() && null !== $happening = $answer ?? $this->next($ticket)) {
            $answer = null;
            $step = $this->machine->next($ticket->progress, $happening->event, new TicketRules(StopAt::Pr === $orders->stopAt(), allowNoTests: $ticket->allowNoTests));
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
            TicketState::Merging => $this->merge->merge($ticket),
            TicketState::FixingConflict => $this->fixConflict->fix($ticket),
            TicketState::ReadyForYou, TicketState::Stuck, TicketState::Done, TicketState::Skipped => null,
        };
    }
}
