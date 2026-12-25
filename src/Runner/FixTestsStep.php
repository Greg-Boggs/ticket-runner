<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\CheckState;
use App\GitHub\GitHub;
use App\Prompt\Placeholder;
use App\Prompt\PromptWriter;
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

    public function __construct(
        private GitHub $gitHub,
        private PullRequests $pullRequests,
        private AgentWork $agents,
        private PromptWriter $prompts,
        private FailedLogs $logs,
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
            $prompt = CheckState::Failed === $checks->state
                ? $this->prompts->write($ticket, AgentStep::FixTests, [
                    Placeholder::Pr->value => '#'.$pr->number,
                    Placeholder::Commit->value => $pr->commit,
                    Placeholder::TestLog->value => fn (): string => $this->logs->of($ticket->repository, $checks),
                ])
                : "The tests on PR #{$pr->number} do not fail any more. Do what the note below asks, run the tests, and push to the same branch. Do not open another PR.";
            $work = $this->agents->carryOn($ticket, AgentStep::FixTests, $pr->commit, $prompt, self::RESULT);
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
}
