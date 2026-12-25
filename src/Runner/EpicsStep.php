<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\Prompt\PromptWriter;
use App\Storage\Database;
use App\Storage\NoteStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;

/**
 * Has an agent split the project into epics once the docs are merged.
 *
 * The agent only writes them. The app makes the issues, so that a crash cannot make one twice. The job belongs to the
 * ticket for the docs, which is where you find its chat.
 */
final readonly class EpicsStep
{
    /** GitHub allows 256 characters. */
    private const int MAX_TITLE = 250;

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

    public function __construct(
        private GitHub $gitHub,
        private Git $git,
        private AgentWork $agents,
        private PromptWriter $prompts,
        private Worktrees $worktrees,
        private Database $database,
        private TicketStore $tickets,
        private NoteStore $notes,
    ) {
    }

    /**
     * Leaves the epics as notes, which are made on GitHub next. Returns what went wrong, or null.
     */
    public function write(Ticket $docs): ?string
    {
        $work = $this->agents->resume($docs, AgentStep::Epics, self::RESULT);
        if (null === $work) {
            if ($this->agents->isWorkingOn($docs)) {
                throw new CannotContinue(\sprintf('An agent is still working on #%d. Stop it in its chat, or wait until it is done.', $docs->number));
            }
            $base = $this->git->latest($docs->folder, $this->gitHub->defaultBranch($docs->repository));
            $work = $this->agents->start($docs, AgentStep::Epics, $base, $this->prompts->write($docs, AgentStep::Epics), self::RESULT);
        }
        $epics = self::read($work->outcome->result);
        $problem = AgentWork::problem($work->outcome) ?? match ($epics) {
            null => new Happening(TicketEvent::AgentFailed, 'The agent did not return a list of epics. '.$work->outcome->message),
            [] => new Happening(TicketEvent::AgentFailed, 'The agent found nothing to build in the docs.'),
            default => null,
        };
        if (null !== $problem) {
            // With this in the history, the next try starts a new agent.
            $this->tickets->advance($docs, $docs->progress, $problem);

            return \sprintf('The epics are not made. %s Go tries it again with a new agent. You can change its prompt on the Setup page.', trim($problem->detail));
        }

        $this->database->transaction(function () use ($docs, $epics): void {
            foreach ($epics ?? [] as $epic) {
                $this->notes->add($docs->projectId, 0, $epic['title'], $epic['body'], NoteStore::EPIC);
            }
            $this->tickets->advance($docs, $docs->progress, new Happening(TicketEvent::EpicsWritten, implode("\n", array_column($epics ?? [], 'title'))));
        });
        $this->worktrees->remove($docs);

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
            if (!\is_array($row) || !\is_string($row['title'] ?? null) || !\is_string($row['body'] ?? null) || '' === trim($row['title'])) {
                return null;
            }
            $epics[] = ['title' => mb_strimwidth(trim($row['title']), 0, self::MAX_TITLE, '…'), 'body' => trim($row['body'])];
        }

        return $epics;
    }
}
