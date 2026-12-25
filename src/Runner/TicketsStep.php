<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\Prompt\Placeholder;
use App\Storage\Database;
use App\Storage\JobStore;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;

/**
 * Has an agent split one epic into tickets.
 *
 * A ticket can only wait for one that comes before it, so they never block each other in a circle.
 */
final readonly class TicketsStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['tickets'],
        'properties' => [
            'tickets' => [
                'type' => 'array',
                'description' => 'In the order in which they have to be built.',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'body', 'criteria', 'after', 'blocked_by'],
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Starts with a verb. No number.'],
                        'body' => ['type' => 'string', 'description' => 'Why, what is in it and what is not, in Markdown. Without the acceptance criteria.'],
                        'criteria' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The acceptance criteria, at least one.'],
                        'after' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The tickets in this list that have to be done first, by their place in it. The first ticket is 1. Only tickets that come before this one.'],
                        'blocked_by' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The issue numbers of tickets in earlier epics that have to be done first. Usually empty.'],
                    ],
                ],
            ],
        ],
    ];

    public function __construct(
        private Planner $planner,
        private GitHub $gitHub,
        private Database $database,
        private ProjectStore $projects,
        private TicketStore $tickets,
        private JobStore $jobs,
        private NoteStore $notes,
    ) {
    }

    /**
     * Leaves the tickets as notes, which are made on GitHub next. Returns what went wrong, or null.
     *
     * @param int $epic the one to do, unless an agent has already been asked about another one
     */
    public function write(Ticket $docs, int $epic): ?string
    {
        $epic = (int) ($this->jobs->current($docs->id, AgentStep::Tickets->value)['epic'] ?? $epic);
        $issue = $this->gitHub->issue($docs->repository, $epic);
        if (!$issue->isOpen) {
            // You closed it, so you do not want it.
            $this->projects->hasTickets($docs->projectId, $epic);

            return null;
        }
        $work = $this->planner->ask($docs, AgentStep::Tickets, self::RESULT, [
            Placeholder::Epic->value => '#'.$epic,
            Placeholder::EpicText->value => \sprintf("# %s\n\n%s", $issue->title, $issue->body),
        ], $epic);
        $problem = AgentWork::problem($work->outcome);
        $known = array_map(static fn (array $row): int => (int) $row['number'], $this->projects->tickets($docs->projectId));
        $tickets = null === $problem ? self::read($work->outcome->result, $known) : '';
        if (\is_string($tickets)) {
            return $this->planner->failed($docs, \sprintf('Epic #%d has no tickets.', $epic), $problem ?? Planner::unusable(trim($tickets.' '.$work->outcome->message)));
        }

        $this->database->transaction(function () use ($docs, $epic, $tickets): void {
            $marks = [];
            foreach ($tickets as $ticket) {
                $marks[] = $this->notes->add($docs->projectId, $epic, $ticket['title'], $ticket['body'], NoteStore::PLANNED, [
                    ...array_map(static fn (int $place): string => $marks[$place - 1], $ticket['after']),
                    ...$ticket['blockedBy'],
                ]);
            }
            $this->projects->hasTickets($docs->projectId, $epic);
            $this->tickets->advance($docs, $docs->progress, new Happening(TicketEvent::TicketsWritten, \sprintf("Epic #%d\n%s", $epic, implode("\n", array_column($tickets, 'title')))));
        });
        $this->planner->done($docs);

        return null;
    }

    /**
     * @param array<mixed>|null $result
     * @param list<int>         $known  the tickets that exist
     *
     * @return non-empty-list<array{title: string, body: string, after: list<int>, blockedBy: list<int>}>|string the tickets, or what is wrong with them
     */
    private static function read(?array $result, array $known): array|string
    {
        if (!\is_array($result['tickets'] ?? null)) {
            return 'The agent did not return a list of tickets.';
        }
        $tickets = [];
        foreach ($result['tickets'] as $row) {
            $title = \is_array($row) ? Planner::title($row['title'] ?? null) : null;
            if (null === $title || !\is_string($row['body'] ?? null) || !\is_array($row['criteria'] ?? null) || !\is_array($row['after'] ?? null) || !\is_array($row['blocked_by'] ?? null)) {
                return 'The agent did not return a list of tickets.';
            }
            $criteria = array_filter(array_map(static fn (mixed $line): string => \is_string($line) ? trim((string) preg_replace('/\s+/', ' ', $line)) : '', $row['criteria']), static fn (string $line): bool => '' !== $line);
            if ([] === $criteria) {
                return \sprintf('The agent wrote no acceptance criteria for "%s".', $title);
            }
            $after = array_values(array_unique(array_filter($row['after'], is_int(...))));
            $blockedBy = array_values(array_unique(array_filter($row['blocked_by'], is_int(...))));
            if ([] !== array_filter($after, static fn (int $place): bool => $place < 1 || $place > \count($tickets)) || [] !== array_diff($blockedBy, $known)) {
                return \sprintf('The agent said that "%s" waits for a ticket that does not come before it.', $title);
            }
            $tickets[] = [
                'title' => $title,
                'body' => trim($row['body'])."\n\n## Acceptance criteria\n\n- [ ] ".implode("\n- [ ] ", $criteria),
                'after' => $after,
                'blockedBy' => $blockedBy,
            ];
        }

        return [] === $tickets ? 'The agent found nothing to do for it. If that is right, close the epic on GitHub.' : $tickets;
    }
}
