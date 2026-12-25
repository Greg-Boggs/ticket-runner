<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\GitHub\PullRequest;
use App\GitHub\PullRequestState;

/**
 * Looks up a ticket's PR.
 *
 * For some seconds after a push, GitHub's API can still name the old commit. So the commit comes from the Git server,
 * which is right at once. Every step gets the PR from here, or it could test or review code that is out of date.
 */
final readonly class PullRequests
{
    public function __construct(private GitHub $gitHub, private Git $git)
    {
    }

    public function open(Ticket $ticket): ?PullRequest
    {
        $pr = $this->newest($ticket);

        return PullRequestState::Open === $pr?->state ? $pr : null;
    }

    /**
     * The ticket's PR whether it is open or not. An open one comes first.
     */
    public function newest(Ticket $ticket): ?PullRequest
    {
        $pr = $this->gitHub->pullRequestFor($ticket->repository, $ticket->branch());
        if (PullRequestState::Open !== $pr?->state) {
            // Its branch may be gone.
            return $pr;
        }

        return new PullRequest($pr->number, $pr->state, $this->commit($ticket), $pr->url, $pr->hasConflict);
    }

    public function hasMovedFrom(Ticket $ticket, string $commit): bool
    {
        return $this->commit($ticket) !== $commit;
    }

    /**
     * The files that a commit of the ticket's branch changes and that are not documentation.
     *
     * @return list<string>
     */
    public function otherThanDocs(Ticket $ticket, string $commit): array
    {
        $main = $this->git->latest($ticket->folder, $this->gitHub->defaultBranch($ticket->repository));

        return DocsOnly::others($this->git->changed($ticket->folder, $main, $commit));
    }

    private function commit(Ticket $ticket): string
    {
        return $this->git->latest($ticket->folder, $ticket->branch());
    }
}
