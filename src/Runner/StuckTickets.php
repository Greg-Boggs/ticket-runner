<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;
use App\Ticket\TicketMachine;
use App\Ticket\TicketRules;
use App\Ticket\TicketState;

/**
 * What you can decide about a stuck ticket, and the label that shows on GitHub that one waits for you.
 */
final readonly class StuckTickets
{
    private const string LABEL = 'needs-human';

    public function __construct(
        private TicketStore $tickets,
        private TicketMachine $machine,
        private AgentWork $agents,
        private GitHub $gitHub,
    ) {
    }

    /**
     * Goes back to where the ticket got stuck. The next agent gets the note, if there is one.
     */
    public function retry(Ticket $ticket, string $note): void
    {
        // A second message would only wait behind the work that is still going on.
        if ($this->agents->isWorkingOn($ticket)) {
            throw new CannotContinue(\sprintf('The agent is still working on #%d. Wait until it is done or stop it in its chat, and then try again.', $ticket->number));
        }
        $note = trim($note);
        $this->decide($ticket, '' === $note ? TicketEvent::YouRetried : TicketEvent::YouSentNotes, $note);
    }

    public function skip(Ticket $ticket): void
    {
        $this->decide($ticket, TicketEvent::YouSkipped);
    }

    /**
     * Closes the issue too, because that is what lets the tickets behind it start.
     */
    public function finishedByHand(Ticket $ticket): void
    {
        if (TicketState::Stuck === $ticket->progress->state) {
            $this->gitHub->closeIssue($ticket->repository, $ticket->number);
        }
        $this->decide($ticket, TicketEvent::YouFinishedByHand);
    }

    /**
     * Puts the label on every stuck ticket and takes it off the others. Whatever fails is tried again next time.
     */
    public function label(int $projectId): void
    {
        foreach ($this->tickets->wronglyLabelled($projectId) as $ticket) {
            $isStuck = TicketState::Stuck === $ticket->progress->state;
            if ($isStuck) {
                $this->gitHub->addLabel($ticket->repository, $ticket->number, self::LABEL);
            } else {
                $this->gitHub->removeLabel($ticket->repository, $ticket->number, self::LABEL);
            }
            $this->tickets->labelled($ticket, $isStuck);
        }
    }

    private function decide(Ticket $ticket, TicketEvent $event, string $detail = ''): void
    {
        if (TicketState::Stuck !== $ticket->progress->state) {
            throw new CannotContinue(\sprintf('#%d is not stuck any more.', $ticket->number));
        }
        $step = $this->machine->next($ticket->progress, $event, new TicketRules(stopAtEachPr: true));
        $this->tickets->advance($ticket, $step->progress, new Happening($event, $detail));
    }
}
