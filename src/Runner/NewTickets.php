<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\Storage\Database;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;

/**
 * Makes the tickets that you asked for, on the review page or by starting the docs, and puts them in the queue.
 *
 * The app can stop at any moment. An issue has a mark in it, so a second try finds it and does not make another one.
 */
final readonly class NewTickets
{
    public function __construct(private Database $database, private NoteStore $notes, private ProjectStore $projects, private GitHub $gitHub)
    {
    }

    public function make(int $projectId): void
    {
        foreach ($this->notes->all($projectId) as $note) {
            $repository = $this->projects->repository($projectId);
            $epic = 0 === $note['epic_number'] ? null : (int) $note['epic_number'];
            $number = $this->gitHub->createIssue($repository, (string) $note['title'], (string) $note['body'], (string) $note['mark'], $epic);
            $this->database->transaction(function () use ($projectId, $note, $epic, $number): void {
                if (null === $this->projects->findTicket($projectId, $number)) {
                    $this->projects->addTicket($projectId, $number, (string) $note['title'], $epic, 'docs' === $note['kind']);
                }
                $this->notes->remove((int) $note['id']);
            });
        }
    }
}
