<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\Storage\Database;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;

/**
 * Makes the issues that are still to be made on GitHub, and puts them in the project.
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
        while (null !== $note = $this->notes->all($projectId)[0] ?? null) {
            $repository = $this->projects->repository($projectId);
            $epic = 0 === $note['epic_number'] ? null : (int) $note['epic_number'];
            $number = $this->gitHub->createIssue($repository, (string) $note['title'], (string) $note['body'], (string) $note['mark'], $epic, array_values(array_filter((array) json_decode((string) $note['blocked_by'], true), is_int(...))));
            $isEpic = NoteStore::EPIC === $note['kind'];
            if ($isEpic) {
                $this->gitHub->addLabel($repository, $number, GitHub::EPIC);
            }
            $this->database->transaction(function () use ($projectId, $note, $epic, $number, $isEpic): void {
                if ($isEpic) {
                    $this->projects->addEpic($projectId, $number, (string) $note['title']);
                } elseif (null === $this->projects->findTicket($projectId, $number)) {
                    $this->projects->addTicket($projectId, $number, (string) $note['title'], $epic, NoteStore::DOCS === $note['kind']);
                }
                $this->notes->made($note, $number);
            });
        }
    }
}
