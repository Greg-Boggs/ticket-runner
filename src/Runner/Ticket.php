<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\Repository;
use App\Ticket\TicketProgress;

/**
 * A ticket as the app last saved it, with what the runner needs to know about its project.
 */
final readonly class Ticket
{
    public function __construct(
        public int $id,
        public int $projectId,
        public int $number,
        public string $title,
        public Repository $repository,
        public string $folder,
        public bool $allowNoTests,
        public TicketProgress $progress,
        public ?int $prNumber,
        public ?string $buildThread,
        public ?string $testedCommit,
        /** What you wrote when you sent the ticket back, if that is the last thing that happened to it. */
        public ?string $note = null,
        /** Whether this is the one that writes the project's docs. */
        public bool $isDocs = false,
    ) {
    }

    /**
     * The step that opens the PR.
     */
    public function firstStep(): AgentStep
    {
        return $this->isDocs ? AgentStep::Docs : AgentStep::Build;
    }

    /**
     * Always the same for a ticket. T3 refuses a branch that exists, so a ticket cannot be built twice at once.
     */
    public function branch(): string
    {
        return 'ticket/'.$this->number;
    }

    /**
     * The branch for a review, which gets its own worktree.
     */
    public function reviewBranch(int $attempt): string
    {
        return \sprintf('review/%d-%d', $this->number, $attempt);
    }

    /**
     * The branch for writing the epics, the tickets of one, or the report. Nothing is pushed from it.
     */
    public function planningBranch(AgentStep $step, int $attempt): string
    {
        return \sprintf('%s/%d-%d', $step->value, $this->number, $attempt);
    }

    /**
     * Whether the app made this branch for this ticket.
     */
    public function owns(string $branch): bool
    {
        return $branch === $this->branch() || 1 === preg_match(\sprintf('~^(?:review|epics|tickets|report)/%d-~', $this->number), $branch);
    }
}
