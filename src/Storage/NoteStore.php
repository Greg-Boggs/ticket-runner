<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * Issues that are still to be made on GitHub: tickets that you asked for on the review page, the one for the docs, and epics.
 */
final readonly class NoteStore
{
    public const string TICKET = 'ticket';
    public const string DOCS = 'docs';
    public const string EPIC = 'epic';

    public function __construct(private Database $database)
    {
    }

    /**
     * @param int                                $epic zero stands for no epic
     * @param self::TICKET|self::DOCS|self::EPIC $kind
     */
    public function add(int $projectId, int $epic, string $title, string $body, string $kind = self::TICKET): void
    {
        $this->database->insert('note', ['project_id' => $projectId, 'epic_number' => $epic, 'title' => $title, 'body' => $body, 'mark' => bin2hex(random_bytes(8)), 'kind' => $kind]);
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
