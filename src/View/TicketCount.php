<?php

declare(strict_types=1);

namespace App\View;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\GitHub\ListedTicket;
use App\Project\Project;
use App\Storage\GitHubTicketStore;
use App\Storage\ProjectStore;
use Symfony\Component\Clock\ClockInterface;

/**
 * Compares the tickets in the runner with those on GitHub.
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
     * @return array{runner: int, gitHub: ?int, open: int, missing: array{open: list<ListedTicket>, closed: list<ListedTicket>}, problem: ?string}
     */
    public function of(int $projectId): array
    {
        $numbers = array_map(intval(...), array_column($this->projects->tickets($projectId), 'number'));
        $tickets = $this->store->tickets($projectId);
        $missing = array_filter($tickets ?? [], static fn (ListedTicket $ticket): bool => !\in_array($ticket->number, $numbers, true));

        return [
            'runner' => \count($numbers),
            'gitHub' => null === $tickets ? null : \count($tickets),
            'open' => \count(array_filter($tickets ?? [], static fn (ListedTicket $ticket): bool => $ticket->isOpen)),
            'missing' => [
                'open' => array_values(array_filter($missing, static fn (ListedTicket $ticket): bool => $ticket->isOpen)),
                'closed' => array_values(array_filter($missing, static fn (ListedTicket $ticket): bool => !$ticket->isOpen)),
            ],
            'problem' => $this->store->problem($projectId),
        ];
    }
}
