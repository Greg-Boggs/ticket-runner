<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\CheckState;
use App\GitHub\FailedCheck;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\GitHub\PullRequestState;
use App\Ticket\TicketEvent;
use Symfony\Component\Clock\ClockInterface;

/**
 * Waits for every check on the PR's latest commit.
 */
final readonly class TestStep
{
    private const int POLL = 10;

    /** How long after a push GitHub gets to create the first check. */
    private const int GRACE = 120;

    private const int TIME_LIMIT = 2 * 60 * 60;

    /** GitHub has short outages. This many failures in a row is something else. */
    private const int MAX_ERRORS = 10;

    public function __construct(private GitHub $gitHub, private ClockInterface $clock)
    {
    }

    public function wait(Ticket $ticket): Happening
    {
        $commit = null;
        $since = 0;
        $errors = 0;
        while (true) {
            try {
                $pr = $this->gitHub->pullRequestFor($ticket->repository, $ticket->branch());
                if (null === $pr || PullRequestState::Open !== $pr->state) {
                    return new Happening(TicketEvent::PrMissing, \sprintf('The PR for the branch "%s" is no longer open.', $ticket->branch()));
                }
                if ($pr->commit !== $commit) {
                    $commit = $pr->commit;
                    $since = $this->clock->now()->getTimestamp();
                }
                $checks = $this->gitHub->checks($ticket->repository, $commit);
                $errors = 0;
            } catch (GitHubException $e) {
                if (++$errors >= self::MAX_ERRORS) {
                    throw new CannotContinue('GitHub keeps failing: '.$e->getMessage(), previous: $e);
                }
                $this->clock->sleep(self::POLL);
                continue;
            }

            $waited = $this->clock->now()->getTimestamp() - $since;
            switch ($checks->state) {
                case CheckState::Passed:
                    return new Happening(TicketEvent::TestsPassed, $commit, $pr->number, testedCommit: $commit);
                case CheckState::Failed:
                    return new Happening(TicketEvent::TestsFailed, implode("\n", array_map(static fn (FailedCheck $check): string => trim($check->name.' '.$check->url), $checks->failed)), $pr->number);
                case CheckState::None:
                    if ($waited >= self::GRACE) {
                        return new Happening(TicketEvent::NoTestsFound, 'No checks ran on '.$commit, $pr->number, testedCommit: $ticket->allowNoTests ? $commit : null);
                    }
                    break;
                case CheckState::Pending:
                    if ($waited >= self::TIME_LIMIT) {
                        return new Happening(TicketEvent::TestsNeverFinished, \sprintf('The checks on %s are still running after %d minutes.', $commit, intdiv($waited, 60)), $pr->number);
                    }
            }
            $this->clock->sleep(self::POLL);
        }
    }
}
