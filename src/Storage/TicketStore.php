<?php

declare(strict_types=1);

namespace App\Storage;

use App\GitHub\Repository;
use App\Runner\Happening;
use App\Runner\Ticket;
use App\Ticket\StuckReason;
use App\Ticket\TicketEvent;
use App\Ticket\TicketProgress;
use App\Ticket\TicketState;
use Psr\Clock\ClockInterface;

final readonly class TicketStore
{
    public function __construct(private Database $database, private ClockInterface $clock)
    {
    }

    public function get(int $id): Ticket
    {
        $rows = $this->database->select(
            'SELECT t.*, p.repository, p.folder, p.github_account, p.allow_no_tests, (SELECT CASE WHEN h.event = :notes THEN h.detail END FROM history h WHERE h.ticket_id = t.id ORDER BY h.id DESC LIMIT 1) AS note FROM ticket t JOIN project p ON p.id = t.project_id WHERE t.id = :id',
            ['id' => $id, 'notes' => TicketEvent::YouSentNotes->value],
        );
        $row = $rows[0] ?? throw new \OutOfBoundsException(\sprintf('There is no ticket with id %d.', $id));

        return new Ticket(
            id: (int) $row['id'],
            projectId: (int) $row['project_id'],
            number: (int) $row['number'],
            title: (string) $row['title'],
            repository: new Repository((string) $row['repository'], (string) $row['github_account']),
            folder: (string) $row['folder'],
            // A new project has no tests yet when its docs are written.
            allowNoTests: 1 === $row['allow_no_tests'] || 'docs' === $row['kind'],
            progress: new TicketProgress(
                TicketState::from((string) $row['state']),
                1 === $row['reviewed'],
                (int) $row['test_fixes'],
                (int) $row['conflict_fixes'],
                null === $row['stuck_reason'] ? null : StuckReason::from((string) $row['stuck_reason']),
                null === $row['stuck_in'] ? null : TicketState::from((string) $row['stuck_in']),
            ),
            prNumber: null === $row['pr_number'] ? null : (int) $row['pr_number'],
            buildThread: null === $row['build_thread'] ? null : (string) $row['build_thread'],
            testedCommit: null === $row['tested_commit'] ? null : (string) $row['tested_commit'],
            note: null === $row['note'] ? null : (string) $row['note'],
            isDocs: 'docs' === $row['kind'],
        );
    }

    /**
     * @return list<array<string, scalar|null>> oldest first
     */
    public function history(int $id): array
    {
        return $this->database->select('SELECT at, event, state, detail FROM history WHERE ticket_id = :id ORDER BY id', ['id' => $id]);
    }

    /**
     * Everything that happened in a project.
     *
     * @return list<array<string, scalar|null>> oldest first
     */
    public function projectHistory(int $projectId): array
    {
        return $this->database->select('SELECT t.number, h.event, h.state FROM history h JOIN ticket t ON t.id = h.ticket_id WHERE t.project_id = :project ORDER BY h.id', ['project' => $projectId]);
    }

    /**
     * Stuck tickets without the label on GitHub, and other tickets with it.
     *
     * @return list<Ticket>
     */
    public function wronglyLabelled(int $projectId): array
    {
        return array_map(
            fn (array $row): Ticket => $this->get((int) $row['id']),
            $this->database->select("SELECT id FROM ticket WHERE project_id = :project AND (state = 'stuck') <> labelled ORDER BY id", ['project' => $projectId]),
        );
    }

    /**
     * @param array<int, int> $positions by the ticket's id
     */
    public function place(array $positions): void
    {
        foreach ($positions as $id => $position) {
            $this->database->run('UPDATE ticket SET position = :position WHERE id = :id', ['id' => $id, 'position' => $position]);
        }
    }

    /**
     * @param list<string> $blockers what blocks the ticket on GitHub now
     */
    public function blockedBy(int $id, array $blockers): void
    {
        $this->database->run('UPDATE ticket SET blocked_by = :blockers WHERE id = :id', ['blockers' => json_encode($blockers, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), 'id' => $id]);
    }

    public function labelled(Ticket $ticket, bool $labelled): void
    {
        $this->database->run('UPDATE ticket SET labelled = :labelled WHERE id = :id', ['labelled' => $labelled, 'id' => $ticket->id]);
    }

    public function lastWorkedOn(): ?Ticket
    {
        $row = $this->database->select('SELECT ticket_id FROM history ORDER BY id DESC LIMIT 1')[0] ?? null;

        return null === $row ? null : $this->get((int) $row['ticket_id']);
    }

    /**
     * Saves where the ticket is now together with the history of how it got there.
     */
    public function advance(Ticket $from, TicketProgress $to, Happening $happening): Ticket
    {
        return $this->database->transaction(function () use ($from, $to, $happening): Ticket {
            $changed = $this->database->run(
                'UPDATE ticket SET state = :state, reviewed = :reviewed, test_fixes = :test_fixes, conflict_fixes = :conflict_fixes,
                    stuck_reason = :stuck_reason, stuck_in = :stuck_in, pr_number = COALESCE(:pr_number, pr_number),
                    build_thread = COALESCE(:build_thread, build_thread), tested_commit = COALESCE(:tested_commit, tested_commit)
                 WHERE id = :id AND state = :from',
                [
                    'id' => $from->id,
                    'from' => $from->progress->state->value,
                    'state' => $to->state->value,
                    'reviewed' => $to->reviewed,
                    'test_fixes' => $to->testFixes,
                    'conflict_fixes' => $to->conflictFixes,
                    'stuck_reason' => $to->stuckReason?->value,
                    'stuck_in' => $to->stuckIn?->value,
                    'pr_number' => $happening->prNumber,
                    'build_thread' => $happening->buildThread,
                    'tested_commit' => $happening->testedCommit,
                ],
            );
            if (1 !== $changed) {
                throw new \LogicException(\sprintf('Ticket #%d was changed by something else.', $from->number));
            }
            $this->database->insert('history', [
                'ticket_id' => $from->id,
                'at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
                'event' => $happening->event->value,
                'state' => $to->state->value,
                'detail' => '' === $happening->detail ? null : $happening->detail,
            ]);

            return $this->get($from->id);
        });
    }
}
