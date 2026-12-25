<?php

declare(strict_types=1);

namespace App\Storage;

use App\Go\GoState;
use App\Go\StopAt;

/**
 * What you told the runner to do in each project, and what it told you.
 */
final readonly class GoStore
{
    public function __construct(private Database $database)
    {
    }

    public function get(int $projectId): GoState
    {
        $row = $this->database->select('SELECT going, stop_at, stop_epic, stop_ticket, go_change, busy, stop_problems FROM project WHERE id = :id', ['id' => $projectId])[0]
            ?? throw new \OutOfBoundsException(\sprintf('There is no project %d.', $projectId));

        return new GoState(
            1 === $row['going'],
            StopAt::from((string) $row['stop_at']),
            null === $row['stop_epic'] ? null : (int) $row['stop_epic'],
            (int) $row['go_change'],
            1 === $row['busy'],
            array_values(array_filter((array) json_decode((string) $row['stop_problems'], true), is_string(...))),
            null === $row['stop_ticket'] ? null : (int) $row['stop_ticket'],
        );
    }

    /**
     * @param int|null $ticket the only one to work on
     */
    public function go(int $projectId, StopAt $stopAt, ?int $epic, ?int $ticket = null): void
    {
        $this->database->run(
            "UPDATE project SET going = 1, stop_at = :stop, stop_epic = :epic, stop_ticket = :ticket, go_change = go_change + 1, stop_problems = '[]' WHERE id = :id",
            ['id' => $projectId, 'stop' => $stopAt->value, 'epic' => $epic, 'ticket' => $ticket],
        );
    }

    /**
     * What the menu says after a stop, until you choose something else.
     */
    public function suggest(int $projectId, StopAt $stopAt): void
    {
        $this->database->run('UPDATE project SET stop_at = :stop WHERE id = :id', ['id' => $projectId, 'stop' => $stopAt->value]);
    }

    /**
     * You can ask to stop at the end of the first epic before there is one.
     */
    public function firstEpicIs(int $projectId, int $epic): void
    {
        $this->database->run("UPDATE project SET stop_epic = :epic WHERE id = :id AND stop_at = 'epic' AND stop_epic IS NULL", ['id' => $projectId, 'epic' => $epic]);
    }

    public function pause(int $projectId): void
    {
        $this->database->run('UPDATE project SET going = 0, go_change = go_change + 1 WHERE id = :id', ['id' => $projectId]);
    }

    /**
     * Notes that the runner is done, unless you pressed something that it has not seen yet.
     *
     * @param list<string> $problems
     */
    public function stopped(int $projectId, int $seenChange, array $problems): void
    {
        $this->database->run(
            'UPDATE project SET going = 0, stop_problems = :problems WHERE id = :id AND go_change = :seen',
            ['id' => $projectId, 'seen' => $seenChange, 'problems' => json_encode($problems, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE)],
        );
    }

    public function clearProblems(int $projectId): void
    {
        $this->database->run("UPDATE project SET stop_problems = '[]' WHERE id = :id", ['id' => $projectId]);
    }

    /**
     * The project to work on now, or null if there is nothing to do. One where an agent was still at work comes first.
     */
    public function next(): ?int
    {
        $row = $this->database->select('SELECT p.id FROM project p WHERE p.going = 1
             ORDER BY EXISTS (SELECT 1 FROM job j JOIN ticket t ON t.id = j.ticket_id WHERE t.project_id = p.id AND j.ended_at IS NULL) DESC, p.id LIMIT 1')[0] ?? null;

        return null === $row ? null : (int) $row['id'];
    }

    /**
     * For when a runner starts. An earlier one may have died in the middle of something.
     */
    public function nobodyIsBusy(): void
    {
        $this->database->run('UPDATE project SET busy = 0');
    }

    public function busy(int $projectId, bool $busy): void
    {
        $this->database->run('UPDATE project SET busy = :busy WHERE id = :id', ['id' => $projectId, 'busy' => $busy]);
    }

    /**
     * Changes with everything that happens to the project's tickets, with their order and with the plan, so a page can say what it was showing.
     */
    public function version(int $projectId): string
    {
        $row = $this->database->select(
            "SELECT (SELECT COALESCE(MAX(h.id), 0) FROM history h JOIN ticket t ON t.id = h.ticket_id WHERE t.project_id = :project) AS history,
                    (SELECT GROUP_CONCAT(number || ':' || position || ':' || COALESCE(epic_number, 0) ORDER BY id) FROM ticket WHERE project_id = :project) AS tickets,
                    (SELECT go_change FROM project WHERE id = :project) AS change,
                    (SELECT plan FROM project WHERE id = :project) AS plan",
            ['project' => $projectId],
        )[0] ?? [];

        return hash('xxh128', implode('-', $row));
    }
}
