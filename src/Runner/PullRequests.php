<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\GitHub\PullRequest;
use App\GitHub\PullRequestState;
use Symfony\Component\Clock\ClockInterface;

/**
 * Looks up a ticket's PR on GitHub.
 */
final readonly class PullRequests
{
    public function __construct(private GitHub $gitHub, private ClockInterface $clock)
    {
    }

    public function open(Ticket $ticket): ?PullRequest
    {
        $pr = $this->gitHub->pullRequestFor($ticket->repository, $ticket->branch());

        return PullRequestState::Open === $pr?->state ? $pr : null;
    }

    /**
     * Whether something was pushed after the given commit. GitHub can take a few seconds to show a push.
     */
    public function hasMovedFrom(Ticket $ticket, string $commit): bool
    {
        for ($try = 1; $try <= 4; ++$try) {
            if (null !== ($pr = $this->open($ticket)) && $pr->commit !== $commit) {
                return true;
            }
            if ($try < 4) {
                $this->clock->sleep(5);
            }
        }

        return false;
    }
}
