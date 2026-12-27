<?php

declare(strict_types=1);

namespace App\View;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\GitHub\ListedTicket;
use App\Project\Project;
use App\Storage\GitHubTicketStore;
use App\Storage\ProjectStore;
use App\Ticket\TicketState;
use Symfony\Component\Clock\ClockInterface;

/**
 * Compares the open tickets in the runner with those on GitHub.
 */
final readonly class TicketCount
{
    private const int SECONDS = 60;

    public function __construct(
        private GitHub $gitHub,
        private GitHubTicketStore $store,
        private ProjectStore $projects,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Asks GitHub if the last time is too long ago.
     */
    public function look(Project $project): void
    {
        if (!$this->store->claim($project->id, $this->clock->now()->getTimestamp(), self::SECONDS)) {
            return;
        }
        try {
            $this->store->save($project->id, $this->gitHub->tickets($project->repository));
        } catch (GitHubException $e) {
            $this->store->saveProblem($project->id, $e->getMessage());
        }
    }

    /**
     * What is known, without asking GitHub.
     *
     * @return array{runner: int, gitHub: ?int, missing: list<ListedTicket>, problem: ?string}
     */
    public function of(int $projectId): array
    {
        $rows = $this->projects->tickets($projectId);
        $numbers = array_map(intval(...), array_column($rows, 'number'));
        $tickets = $this->store->tickets($projectId);

        return [
            // The issue of a skipped ticket is still open.
            'runner' => \count(array_filter($rows, static fn (array $row): bool => TicketState::Done->value !== $row['state'])),
            'gitHub' => null === $tickets ? null : \count($tickets),
            // One that is done can still be in what GitHub said a moment ago, so this looks at all tickets in the runner.
            'missing' => array_values(array_filter($tickets ?? [], static fn (ListedTicket $ticket): bool => !\in_array($ticket->number, $numbers, true))),
            'problem' => $this->store->problem($projectId),
        ];
    }
}
