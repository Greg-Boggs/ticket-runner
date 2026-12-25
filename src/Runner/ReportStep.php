<?php

declare(strict_types=1);

namespace App\Runner;

use App\Storage\ReviewStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;

/**
 * Has an agent write the summary of a finished project. The rest of the report comes from the app.
 */
final readonly class ReportStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['summary'],
        'properties' => [
            'summary' => ['type' => 'string', 'description' => 'The summary, as plain text.'],
        ],
    ];

    public function __construct(private Planner $planner, private TicketStore $tickets, private ReviewStore $reviews)
    {
    }

    /**
     * The report is there without a summary too, so a failure is only noted.
     *
     * @param Ticket $first the first ticket of the project, which stands for all of it
     */
    public function write(Ticket $first): void
    {
        try {
            $work = $this->planner->ask($first, AgentStep::Report, self::RESULT);
            $summary = $work->outcome->result['summary'] ?? null;
            $summary = \is_string($summary) ? trim($summary) : '';
            $problem = AgentWork::problem($work->outcome) ?? ('' === $summary ? Planner::unusable('The agent did not return a summary. '.$work->outcome->message) : null);
        } catch (LostContact $e) {
            // It may still be working. The runner looks for it again.
            throw $e;
        } catch (CannotContinue $e) {
            $this->reviews->report($first->projectId, null, $e->getMessage());

            return;
        }
        if (null !== $problem) {
            $this->reviews->report($first->projectId, null, $this->planner->failed($first, 'The summary is not written.', $problem));

            return;
        }
        $this->reviews->report($first->projectId, $summary, null);
        $this->tickets->advance($first, $first->progress, new Happening(TicketEvent::ReportWritten));
        $this->planner->done($first);
    }
}
