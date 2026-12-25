<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * Tickets that you asked for, on the review page or by starting the docs, and that are not on GitHub yet.
 */
final readonly class NoteStore
{
    public function __construct(private Database $database)
    {
    }

    /**
     * @param int  $epic   zero stands for no epic
     * @param bool $isDocs for the ticket that writes the docs, which does not come from a review
     */
    public function add(int $projectId, int $epic, string $title, string $body, bool $isDocs = false): void
    {
        $this->database->insert('note', ['project_id' => $projectId, 'epic_number' => $epic, 'title' => $title, 'body' => $body, 'mark' => bin2hex(random_bytes(8)), 'kind' => $isDocs ? 'docs' : 'ticket']);
    }

    /**
     * @return list<array<string, scalar|null>> oldest first
     */
    public function all(int $projectId): array
    {
        return $this->database->select('SELECT * FROM note WHERE project_id = :project ORDER BY id', ['project' => $projectId]);
    }

    public function remove(int $id): void
    {
        $this->database->run('DELETE FROM note WHERE id = :id', ['id' => $id]);
    }
}
