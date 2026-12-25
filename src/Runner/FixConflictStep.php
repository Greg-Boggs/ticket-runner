<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\Ticket\TicketEvent;

/**
 * Has the thread that built the ticket bring in the newest code and resolve the conflict.
 */
final readonly class FixConflictStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['reason'],
        'properties' => [
            'reason' => ['type' => 'string', 'description' => 'What conflicted and how you resolved it, or why you could not.'],
        ],
    ];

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
        $work = $this->agents->resume($ticket, AgentStep::FixConflict, self::RESULT);
        if (null === $work) {
            if ($pr->commit !== $ticket->testedCommit && null === $ticket->note) {
                // Something was pushed since the conflict, so test that first.
                return new Happening(TicketEvent::FixPushed, $pr->commit);
            }
            $prompt = self::prompt($pr->number, $this->gitHub->defaultBranch($ticket->repository));
            $work = $this->agents->carryOn($ticket, AgentStep::FixConflict, $pr->commit, $prompt, self::RESULT);
        }
        $outcome = $work->outcome;
        $problem = AgentWork::problem($outcome);
        if (null !== $problem) {
            return $problem;
        }
        $reason = \is_string($outcome->result['reason'] ?? null) ? $outcome->result['reason'] : '';

        return $this->pullRequests->hasMovedFrom($ticket, $work->commit)
            ? new Happening(TicketEvent::FixPushed, $reason)
            : new Happening(TicketEvent::FixHadNoCommit, 'The agent finished without pushing a commit. '.$reason);
    }

    private static function prompt(int $pr, string $base): string
    {
        return <<<PROMPT
            PR #{$pr} cannot merge, because it conflicts with {$base}.

            Fetch origin, merge origin/{$base} into the branch, and resolve the conflicts. Keep what both sides set out to do. Look at the history of {$base} to see why it changed. Then run the tests and push to the same branch. Do not rebase, force a push or open another PR.
            PROMPT;
    }
}
