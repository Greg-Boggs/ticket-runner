<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\GitHub\Issue;
use App\Ticket\TicketEvent;

/**
 * Has an agent build the ticket in a new worktree, then checks on GitHub that the PR is really there.
 */
final readonly class BuildStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['pr', 'summary', 'undone'],
        'properties' => [
            'pr' => ['type' => 'integer', 'description' => 'The number of the PR you opened, or 0 if you did not open one.'],
            'summary' => ['type' => 'string', 'description' => 'What changed, in a few sentences.'],
            'undone' => ['type' => 'string', 'description' => 'Anything the ticket asks for that is not done, and why. Empty if nothing.'],
        ],
    ];

    public function __construct(
        private GitHub $gitHub,
        private PullRequests $pullRequests,
        private Git $git,
        private AgentWork $agents,
    ) {
    }

    public function begin(Ticket $ticket): Happening
    {
        $issue = $this->gitHub->issue($ticket->repository, $ticket->number);
        if (!$issue->isOpen) {
            throw new CannotContinue(\sprintf('Issue #%d is closed on GitHub.', $ticket->number));
        }
        if ([] !== $issue->openBlockers) {
            throw new CannotContinue(\sprintf('Issue #%d is blocked by %s.', $ticket->number, implode(', ', $issue->openBlockers)));
        }

        $this->agents->requireAlone($ticket);

        return new Happening(TicketEvent::Started);
    }

    public function build(Ticket $ticket): Happening
    {
        // The agent may still be working even if its PR is open, so ask about the agent first.
        $work = $this->agents->resume($ticket, AgentStep::Build, self::RESULT);
        if (null === $work) {
            $pr = $this->pullRequests->open($ticket);
            // With a note from you there is more to do, even if the PR is there.
            if (null !== $pr && null === $ticket->note) {
                return new Happening(TicketEvent::PrOpened, $pr->url, $pr->number);
            }
            if ($this->agents->hasBuilt($ticket)) {
                $work = $this->agents->carryOn($ticket, AgentStep::Build, null, self::again($ticket), self::RESULT);
            } else {
                $work = $this->start($ticket);
            }
        }

        // What the agent says about its PR does not count. What GitHub says does.
        $happening = AgentWork::problem($work->outcome) ?? $this->confirm($ticket);

        return new Happening($happening->event, $happening->detail, $happening->prNumber, $work->outcome->threadId);
    }

    private function start(Ticket $ticket): Work
    {
        $issue = $this->gitHub->issue($ticket->repository, $ticket->number);
        $base = $this->git->latest($ticket->folder, $this->gitHub->defaultBranch($ticket->repository));

        return $this->agents->start($ticket, AgentStep::Build, $base, self::prompt($ticket, $issue), self::RESULT);
    }

    private function confirm(Ticket $ticket): Happening
    {
        $pr = $this->pullRequests->open($ticket);

        return null === $pr
            ? new Happening(TicketEvent::PrMissing, \sprintf('The agent finished, but GitHub has no open PR for the branch "%s".', $ticket->branch()))
            : new Happening(TicketEvent::PrOpened, $pr->url, $pr->number);
    }

    private static function again(Ticket $ticket): string
    {
        return <<<PROMPT
            You stopped before GitHub issue #{$ticket->number} was done. Carry on from what is in your worktree now.

            When the work is done and the tests pass, push the branch {$ticket->branch()}. Make sure that it has one open PR against the default branch, with "Closes #{$ticket->number}" in its description. Do not merge it.

            Nobody is watching, so make reasonable decisions yourself. If something in the ticket cannot be done here, leave it out and report it as undone.
            PROMPT;
    }

    private static function prompt(Ticket $ticket, Issue $issue): string
    {
        return <<<PROMPT
            Do GitHub issue #{$ticket->number} in {$ticket->repository->name}. Do not start any other ticket.

            You are in a new worktree on the branch {$ticket->branch()}. Stay on it. Follow the repository's own instructions, and run its tests before you finish.

            When the work is done, push this branch and open one PR against the default branch, with "Closes #{$ticket->number}" in its description. Do not merge it.

            Nobody is watching, so make reasonable decisions yourself. If something in the ticket cannot be done here, leave it out and report it as undone.

            # {$issue->title}

            {$issue->body}
            PROMPT;
    }
}
