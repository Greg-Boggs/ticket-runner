<?php

declare(strict_types=1);

namespace App\Runner;

use App\Prompt\Placeholder;
use App\Prompt\PromptWriter;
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
        private PullRequests $pullRequests,
        private AgentWork $agents,
        private PromptWriter $prompts,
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
            $prompt = $this->prompts->write($ticket, AgentStep::FixConflict, [Placeholder::Pr->value => '#'.$pr->number, Placeholder::Commit->value => $pr->commit]);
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
}
