<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\Checks;
use App\GitHub\CheckState;
use App\GitHub\GitHub;
use App\Ticket\TicketEvent;

/**
 * Sends the failing logs to the thread that built the ticket.
 */
final readonly class FixTestsStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['outcome', 'reason'],
        'properties' => [
            'outcome' => ['type' => 'string', 'enum' => ['fixed', 'not_caused_by_this_pr']],
            'reason' => ['type' => 'string', 'description' => 'What was wrong and what you changed, or why this PR did not cause it.'],
        ],
    ];

    /** For all the logs in one prompt together. */
    private const int MAX_LOG = 40_000;

    public function __construct(
        private GitHub $gitHub,
        private PullRequests $pullRequests,
        private AgentWork $agents,
    ) {
    }

    public function fix(Ticket $ticket): Happening
    {
        $pr = $this->pullRequests->open($ticket);
        if (null === $pr) {
            return new Happening(TicketEvent::PrMissing, 'The PR is no longer open.');
        }
        $work = $this->agents->resume($ticket, AgentStep::FixTests, self::RESULT);
        if (null === $work) {
            $checks = $this->gitHub->checks($ticket->repository, $pr->commit);
            if (CheckState::Failed !== $checks->state && null === $ticket->note) {
                // Something was pushed since the failure, so there is a new result to wait for.
                return new Happening(TicketEvent::FixPushed, $pr->commit);
            }
            $work = $this->agents->carryOn($ticket, AgentStep::FixTests, $pr->commit, $this->prompt($ticket, $checks, $pr->number), self::RESULT);
        }
        $outcome = $work->outcome;
        $problem = AgentWork::problem($outcome);
        if (null !== $problem) {
            return $problem;
        }
        $reason = \is_string($outcome->result['reason'] ?? null) ? $outcome->result['reason'] : '';

        // A new commit settles it, whatever the agent says. The tests decide whether it helped.
        return match (true) {
            $this->pullRequests->hasMovedFrom($ticket, $work->commit) => new Happening(TicketEvent::FixPushed, $reason),
            'not_caused_by_this_pr' === ($outcome->result['outcome'] ?? null) => new Happening(TicketEvent::FailureNotOurs, $reason),
            default => new Happening(TicketEvent::FixHadNoCommit, 'The agent finished without pushing a commit. '.$reason),
        };
    }

    private function prompt(Ticket $ticket, Checks $checks, int $pr): string
    {
        if (CheckState::Failed !== $checks->state) {
            return "The tests on PR #{$pr} do not fail any more. Do what the note below asks, run the tests, and push to the same branch. Do not open another PR.";
        }
        $logs = '';
        $each = intdiv(self::MAX_LOG, max(1, \count($checks->failed)));
        foreach ($checks->failed as $check) {
            $log = $this->gitHub->log($ticket->repository, $check);
            $logs .= \sprintf("\n\n## %s\n\n%s\n\n%s", $check->name, $check->url, null === $log
                ? 'This check has no log that the app can read. Follow the link if you can.'
                : self::shorten($log, $each));
        }

        return <<<PROMPT
            The tests failed on PR #{$pr}.

            Find the cause, fix it, run the tests, and push to the same branch. Do not skip, delete or weaken a test to make it pass. Do not open another PR.

            If this PR did not cause the failure, for example because a service was down, change nothing and say so.

            # Failed checks{$logs}
            PROMPT;
    }

    /**
     * Keeps the end of the part that failed, which is where the reason usually is.
     */
    public static function shorten(string $log, int $limit): string
    {
        // GitHub puts a time in front of every line, and cleans up after the step that failed.
        $log = preg_replace('/^\x{FEFF}?\d{4}-\d\d-\d\dT[\d:.]+Z /mu', '', $log) ?? $log;
        $error = strrpos($log, '##[error]');
        if (false !== $error) {
            $end = strpos($log, "\n", $error);
            $log = false === $end ? $log : substr($log, 0, $end);
        }
        $log = trim($log);
        if (\strlen($log) <= $limit) {
            return $log;
        }
        $kept = mb_strcut($log, \strlen($log) - $limit, null, 'UTF-8');
        $line = strpos($kept, "\n");

        return \sprintf("[The first part of this log was left out. This is the last %d KB.]\n", intdiv($limit, 1000)).(false === $line ? $kept : substr($kept, $line + 1));
    }
}
