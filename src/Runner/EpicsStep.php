<?php

declare(strict_types=1);

namespace App\Runner;

use App\Storage\Database;
use App\Storage\NoteStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;

/**
 * Has an agent split the project into epics.
 */
final readonly class EpicsStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['epics'],
        'properties' => [
            'epics' => [
                'type' => 'array',
                'description' => 'In the order in which they have to be built.',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'body'],
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Short, and without a number.'],
                        'body' => ['type' => 'string', 'description' => 'The text of the issue, in Markdown.'],
                    ],
                ],
            ],
        ],
    ];

    public function __construct(private Planner $planner, private Database $database, private TicketStore $tickets, private NoteStore $notes)
    {
    }

    /**
     * Leaves the epics as notes, which are made on GitHub next. Returns what went wrong, or null.
     */
    public function write(Ticket $docs): ?string
    {
        $work = $this->planner->ask($docs, AgentStep::Epics, self::RESULT);
        $epics = self::read($work->outcome->result);
        $problem = AgentWork::problem($work->outcome) ?? match ($epics) {
            null => Planner::unusable('The agent did not return a list of epics. '.$work->outcome->message),
            [] => Planner::unusable('The agent found nothing to build in the docs.'),
            default => null,
        };
        if (null !== $problem) {
            return $this->planner->failed($docs, 'The epics are not made.', $problem);
        }

        $this->database->transaction(function () use ($docs, $epics): void {
            foreach ($epics ?? [] as $epic) {
                $this->notes->add($docs->projectId, 0, $epic['title'], $epic['body'], NoteStore::EPIC);
            }
            $this->tickets->advance($docs, $docs->progress, new Happening(TicketEvent::EpicsWritten, implode("\n", array_column($epics ?? [], 'title'))));
        });
        $this->planner->done($docs);

        return null;
    }

    /**
     * @param array<mixed>|null $result
     *
     * @return list<array{title: string, body: string}>|null
     */
    private static function read(?array $result): ?array
    {
        if (!\is_array($result['epics'] ?? null)) {
            return null;
        }
        $epics = [];
        foreach ($result['epics'] as $row) {
            $title = \is_array($row) ? Planner::title($row['title'] ?? null) : null;
            if (null === $title || !\is_string($row['body'] ?? null)) {
                return null;
            }
            $epics[] = ['title' => $title, 'body' => trim($row['body'])];
        }

        return $epics;
    }
}
