<?php

declare(strict_types=1);

namespace App\Storage;

use App\GitHub\Epic;
use App\GitHub\Repository;
use App\Go\StartAt;
use App\Go\StopAt;
use App\Project\Project;
use App\Runner\CannotContinue;
use Psr\Clock\ClockInterface;

final readonly class ProjectStore
{
    private const string NOT_STARTED = "t.state = 'waiting' AND NOT EXISTS (SELECT 1 FROM history h WHERE h.ticket_id = t.id) AND NOT EXISTS (SELECT 1 FROM job j WHERE j.ticket_id = t.id)";

    public function __construct(private Database $database, private ClockInterface $clock)
    {
    }

    public function add(string $name, string $repository, string $folder, string $githubAccount, bool $allowNoTests = false): int
    {
        return $this->database->insert('project', [
            'name' => $name,
            'repository' => $repository,
            'folder' => $folder,
            'github_account' => $githubAccount,
            'allow_no_tests' => $allowNoTests,
            // The first thing to stop at is the PR with the docs.
            'stop_at' => StopAt::Pr->value,
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ]);
    }

    /**
     * Adds a ticket to the end of the project's queue.
     */
    public function addTicket(int $projectId, int $number, string $title, ?int $epicNumber, bool $isDocs = false): int
    {
        return $this->database->transaction(function () use ($projectId, $number, $title, $epicNumber, $isDocs): int {
            $last = $this->database->select('SELECT COALESCE(MAX(position), 0) AS position FROM ticket WHERE project_id = :project', ['project' => $projectId]);
            if (null !== $epicNumber) {
                // If you opened the epic again for this ticket, it has to be closed again later.
                $this->database->run('UPDATE epic SET closed = 0 WHERE project_id = :project AND number = :number', ['project' => $projectId, 'number' => $epicNumber]);
            }

            return $this->database->insert('ticket', [
                'project_id' => $projectId,
                'number' => $number,
                'title' => $title,
                'epic_number' => $epicNumber,
                'position' => (int) ($last[0]['position'] ?? 0) + 1,
                'kind' => $isDocs ? 'docs' : 'ticket',
            ]);
        });
    }

    public function find(int $id): ?Project
    {
        $row = $this->database->select('SELECT * FROM project WHERE id = :id', ['id' => $id])[0] ?? null;

        return null === $row ? null : new Project(
            $id,
            (string) $row['name'],
            new Repository((string) $row['repository'], (string) $row['github_account']),
            (string) $row['folder'],
        );
    }

    public function repository(int $projectId): Repository
    {
        return $this->find($projectId)->repository ?? throw new CannotContinue(\sprintf('There is no project %d.', $projectId));
    }

    /**
     * The name of the project that already uses a repository. Two of them would fight over the same branches.
     */
    public function nameFor(string $repository): ?string
    {
        $row = $this->database->select('SELECT name FROM project WHERE repository = :repository COLLATE NOCASE', ['repository' => $repository])[0] ?? null;

        return null === $row ? null : (string) $row['name'];
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function all(): array
    {
        return $this->database->select(
            "SELECT p.id, p.name, p.repository, COUNT(t.id) AS tickets, COALESCE(SUM(t.state = 'done'), 0) AS done
             FROM project p LEFT JOIN ticket t ON t.project_id = p.id GROUP BY p.id ORDER BY p.name, p.id",
        );
    }

    /**
     * The tickets chosen for a project, epic by epic, after the one for the docs. Once a ticket has started it cannot be taken out.
     *
     * @return list<array<string, scalar|null>>
     */
    public function tickets(int $projectId): array
    {
        return $this->database->select(
            'SELECT t.id, t.number, t.title, t.state, t.stuck_reason, t.test_fixes, t.conflict_fixes, t.pr_number, t.blocked_by, t.position, t.kind, t.epic_number, e.title AS epic_title, NOT ('.self::NOT_STARTED.') AS started
             FROM ticket t LEFT JOIN epic e ON e.project_id = t.project_id AND e.number = t.epic_number
             WHERE t.project_id = :project ORDER BY t.kind <> \'docs\', t.epic_number IS NULL, t.epic_number, t.position',
            ['project' => $projectId],
        );
    }

    /**
     * Saves which tickets were ticked in a list. Only those are ever worked on.
     *
     * @param list<Epic> $epics  what is on GitHub now
     * @param list<int>  $shown  the tickets that were in the list. Any other ticket stays as it is
     * @param list<int>  $ticked
     */
    public function choose(int $projectId, array $epics, array $shown, array $ticked): void
    {
        $this->database->transaction(function () use ($projectId, $epics, $shown, $ticked): void {
            foreach (array_diff($shown, $ticked) as $number) {
                $this->database->run('DELETE FROM ticket AS t WHERE project_id = :project AND number = :number AND '.self::NOT_STARTED, ['project' => $projectId, 'number' => $number]);
            }
            foreach ($epics as $epic) {
                foreach ($epic->tickets as $ticket) {
                    $values = ['blockers' => json_encode($ticket->openBlockers, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), 'title' => $ticket->title, 'epic' => $epic->number, 'project' => $projectId, 'number' => $ticket->number];
                    if (null === $this->findTicket($projectId, $ticket->number) && \in_array($ticket->number, $shown, true) && \in_array($ticket->number, $ticked, true)) {
                        $this->addTicket($projectId, $ticket->number, $ticket->title, $epic->number);
                    }
                    $this->database->run('UPDATE ticket SET title = :title, epic_number = :epic, blocked_by = :blockers WHERE project_id = :project AND number = :number', $values);
                }
                $this->database->run(
                    'INSERT INTO epic (project_id, number, title) VALUES (:project, :number, :title) ON CONFLICT DO UPDATE SET title = excluded.title',
                    ['project' => $projectId, 'number' => $epic->number, 'title' => $epic->title],
                );
            }
            $this->database->run(
                'DELETE FROM epic WHERE project_id = :project AND NOT EXISTS (SELECT 1 FROM ticket t WHERE t.project_id = epic.project_id AND t.epic_number = epic.number) AND NOT planned',
                ['project' => $projectId],
            );
        });
    }

    /**
     * Adds an epic that the app made from the docs, or that was there and needs its tickets.
     */
    public function addEpic(int $projectId, int $number, string $title): void
    {
        $this->database->run(
            'INSERT INTO epic (project_id, number, title, planned) VALUES (:project, :number, :title, 1) ON CONFLICT DO UPDATE SET planned = 1',
            ['project' => $projectId, 'number' => $number, 'title' => $title],
        );
    }

    /** Register an empty GitHub epic for ticket writing, without disturbing local tickets. */
    public function queueEmptyEpic(int $projectId, int $number, string $title): void
    {
        $this->database->run(
            'INSERT INTO epic (project_id, number, title, planned) VALUES (:project, :number, :title, 1)
             ON CONFLICT (project_id, number) DO UPDATE SET planned = 1, ticketed = 0
             WHERE NOT EXISTS (SELECT 1 FROM ticket t WHERE t.project_id = :project AND t.epic_number = :number)',
            ['project' => $projectId, 'number' => $number, 'title' => $title],
        );
    }

    /**
     * The epics that the app made from the docs or wrote the tickets for, in the order in which they have to be built. One that you closed or took all
     * tickets out of does not count.
     *
     * @return array<int, string> the titles, by number
     */
    public function plannedEpics(int $projectId): array
    {
        $epics = [];
        foreach ($this->database->select(
            'SELECT number, title FROM epic e WHERE project_id = :project AND planned AND (NOT ticketed
                OR EXISTS (SELECT 1 FROM ticket t WHERE t.project_id = e.project_id AND t.epic_number = e.number)
                OR EXISTS (SELECT 1 FROM note n WHERE n.project_id = e.project_id AND n.epic_number = e.number)) ORDER BY number',
            ['project' => $projectId],
        ) as $row) {
            $epics[(int) $row['number']] = (string) $row['title'];
        }

        return $epics;
    }

    public function startAt(int $projectId): StartAt
    {
        return StartAt::from((string) ($this->database->select('SELECT start_at FROM project WHERE id = :id', ['id' => $projectId])[0]['start_at'] ?? StartAt::Docs->value));
    }

    public function start(int $projectId, StartAt $startAt): void
    {
        $this->database->run('UPDATE project SET start_at = :start WHERE id = :id', ['id' => $projectId, 'start' => $startAt->value]);
    }

    /**
     * Whether the docs were ever split into epics, or never will be because you started with the report.
     */
    public function isSplit(int $projectId): bool
    {
        return StartAt::Report === $this->startAt($projectId) || [] !== $this->database->select('SELECT 1 FROM epic WHERE project_id = :project AND planned LIMIT 1', ['project' => $projectId]);
    }

    /**
     * The first epic that still needs its tickets from the app. If you chose tickets of it yourself, it has them.
     */
    public function epicWithoutTickets(int $projectId): ?int
    {
        $row = $this->database->select(
            'SELECT number FROM epic e WHERE project_id = :project AND planned AND NOT ticketed
             AND NOT EXISTS (SELECT 1 FROM ticket t WHERE t.project_id = e.project_id AND t.epic_number = e.number) ORDER BY number LIMIT 1',
            ['project' => $projectId],
        )[0] ?? null;

        return null === $row ? null : (int) $row['number'];
    }

    public function hasTickets(int $projectId, int $epic): void
    {
        $this->database->run('UPDATE epic SET ticketed = 1 WHERE project_id = :project AND number = :number', ['project' => $projectId, 'number' => $epic]);
    }

    /**
     * The epics whose tickets are all done or skipped, and that may still be open on GitHub.
     *
     * @return list<int>
     */
    public function epicsToClose(int $projectId): array
    {
        return array_map(static fn (array $row): int => (int) $row['number'], $this->database->select(
            "SELECT number FROM epic e WHERE project_id = :project AND NOT closed
             AND EXISTS (SELECT 1 FROM ticket t WHERE t.project_id = e.project_id AND t.epic_number = e.number)
             AND NOT EXISTS (SELECT 1 FROM ticket t WHERE t.project_id = e.project_id AND t.epic_number = e.number AND t.state NOT IN ('done', 'skipped'))
             AND NOT EXISTS (SELECT 1 FROM note n WHERE n.project_id = e.project_id AND n.epic_number = e.number)
             ORDER BY number",
            ['project' => $projectId],
        ));
    }

    public function epicIsClosed(int $projectId, int $epic): void
    {
        $this->database->run('UPDATE epic SET closed = 1 WHERE project_id = :project AND number = :number', ['project' => $projectId, 'number' => $epic]);
    }

    public function plan(int $projectId): ?string
    {
        $plan = $this->database->select('SELECT plan FROM project WHERE id = :id', ['id' => $projectId])[0]['plan'] ?? null;

        return null === $plan ? null : (string) $plan;
    }

    public function savePlan(int $projectId, string $plan): void
    {
        $this->database->run('UPDATE project SET plan = :plan WHERE id = :id', ['id' => $projectId, 'plan' => $plan]);
    }

    /**
     * What T3 offered for this project when the app last asked, as JSON.
     */
    public function agents(int $projectId): ?string
    {
        $agents = $this->database->select('SELECT agents FROM project WHERE id = :id', ['id' => $projectId])[0]['agents'] ?? null;

        return null === $agents ? null : (string) $agents;
    }

    public function saveAgents(int $projectId, string $agents): void
    {
        $this->database->run('UPDATE project SET agents = :agents WHERE id = :id', ['id' => $projectId, 'agents' => $agents]);
    }

    public function findTicket(int $projectId, int $number): ?int
    {
        $row = $this->database->select('SELECT id FROM ticket WHERE project_id = :project AND number = :number', ['project' => $projectId, 'number' => $number])[0] ?? null;

        return null === $row ? null : (int) $row['id'];
    }
}
