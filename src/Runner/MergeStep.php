<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\GitHub\MergeResult;
use App\GitHub\PullRequestState;
use App\Ticket\TicketEvent;

/**
 * Merges the commit that passed its tests, closes the ticket and tidies up.
 *
 * Everything here is safe to repeat, because the app may stop at any point before the result is saved.
 */
final readonly class MergeStep
{
    public function __construct(
        private GitHub $gitHub,
        private PullRequests $pullRequests,
        private Worktrees $worktrees,
    ) {
    }

    public function merge(Ticket $ticket): Happening
    {
        $pr = $this->pullRequests->newest($ticket);
        if (PullRequestState::Merged === $pr?->state) {
            return $this->finish($ticket);
        }
        if (PullRequestState::Open !== $pr?->state) {
            return new Happening(TicketEvent::PrMissing, 'The PR is no longer open.');
        }
        if (null === $ticket->testedCommit || $pr->commit !== $ticket->testedCommit) {
            return new Happening(TicketEvent::HeadMoved, 'Something was pushed after the tests passed.');
        }

        $merge = $this->gitHub->merge($ticket->repository, $pr->number, $ticket->testedCommit);

        return match ($merge->result) {
            MergeResult::Merged => $this->finish($ticket),
            MergeResult::HeadMoved => new Happening(TicketEvent::HeadMoved, 'Something was pushed after the tests passed.'),
            MergeResult::Conflict => new Happening(TicketEvent::Conflicted, $merge->message),
            MergeResult::Refused => new Happening(TicketEvent::MergeRefused, $merge->message),
        };
    }

    private function finish(Ticket $ticket): Happening
    {
        // GitHub closes the issue only if the PR says so in the right words, and the agent wrote the PR.
        if ($this->gitHub->issue($ticket->repository, $ticket->number)->isOpen) {
            $this->gitHub->closeIssue($ticket->repository, $ticket->number);
        }

        return new Happening(TicketEvent::Merged, implode("\n", $this->worktrees->remove($ticket)));
    }
}
