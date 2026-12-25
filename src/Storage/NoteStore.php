<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * Issues that are still to be made on GitHub: tickets that you asked for on the review page, the one for the docs, epics and their tickets.
 */
final readonly class NoteStore
{
    public const string TICKET = 'ticket';
    public const string DOCS = 'docs';
    public const string EPIC = 'epic';
    /** A ticket that an agent wrote for an epic. */
    public const string PLANNED = 'planned';

    public function __construct(private Database $database)
    {
    }

    /**
     * @param int              $epic      zero stands for no epic
     * @param self::*          $kind
     * @param list<int|string> $blockedBy an issue by its number, or an earlier note by its mark
     *
     * @return string the mark
     */
    public function add(int $projectId, int $epic, string $title, string $body, string $kind = self::TICKET, array $blockedBy = []): string
    {
        $mark = bin2hex(random_bytes(8));
        $this->database->insert('note', ['project_id' => $projectId, 'epic_number' => $epic, 'title' => $title, 'body' => $body, 'mark' => $mark, 'kind' => $kind, 'blocked_by' => json_encode($blockedBy, \JSON_THROW_ON_ERROR)]);

        return $mark;
    }

    /**
     * @return list<array<string, scalar|null>> oldest first
     */
    public function all(int $projectId): array
    {
        return $this->database->select('SELECT * FROM note WHERE project_id = :project ORDER BY id', ['project' => $projectId]);
    }

    /**
     * Notes that an issue was made, for the notes that wait for it.
     *
     * @param array<string, scalar|null> $note
     */
    public function made(array $note, int $number): void
    {
        $this->database->run('UPDATE note SET blocked_by = replace(blocked_by, :mark, :number) WHERE project_id = :project', [
            'mark' => '"'.$note['mark'].'"', 'number' => (string) $number, 'project' => $note['project_id'],
        ]);
        $this->remove((int) $note['id']);
    }

    public function remove(int $id): void
    {
        $this->database->run('DELETE FROM note WHERE id = :id', ['id' => $id]);
    }
}
