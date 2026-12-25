<?php

declare(strict_types=1);

namespace App\Storage;

use App\Runner\Finding;

final readonly class FindingStore
{
    public function __construct(private Database $database)
    {
    }

    /**
     * Replaces everything saved about the ticket's review.
     *
     * @param list<Finding> $findings
     */
    public function save(int $ticketId, array $findings): void
    {
        $this->database->transaction(function () use ($ticketId, $findings): void {
            $this->database->run('DELETE FROM finding WHERE ticket_id = :ticket', ['ticket' => $ticketId]);
            foreach ($findings as $finding) {
                $this->database->insert('finding', [
                    'ticket_id' => $ticketId,
                    'number' => $finding->number,
                    'severity' => $finding->severity,
                    'file' => $finding->file,
                    'problem' => $finding->problem,
                    'fixed' => $finding->fixed,
                    'reason' => '' === $finding->reason ? null : $finding->reason,
                ]);
            }
        });
    }

    /**
     * @return list<Finding>
     */
    public function forTicket(int $ticketId): array
    {
        return array_map(
            self::finding(...),
            $this->database->select('SELECT * FROM finding WHERE ticket_id = :ticket ORDER BY number', ['ticket' => $ticketId]),
        );
    }

    /**
     * Every finding in a project that the agent declined, or never answered.
     *
     * @return array<int, list<Finding>> by the ticket's id
     */
    public function notFixed(int $projectId): array
    {
        $findings = [];
        foreach ($this->database->select('SELECT f.* FROM finding f JOIN ticket t ON t.id = f.ticket_id WHERE t.project_id = :project AND f.fixed IS NOT 1 ORDER BY f.ticket_id, f.number', ['project' => $projectId]) as $row) {
            $findings[(int) $row['ticket_id']][] = self::finding($row);
        }

        return $findings;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function finding(array $row): Finding
    {
        return new Finding(
            (int) $row['number'],
            (string) $row['severity'],
            (string) $row['file'],
            (string) $row['problem'],
            null === $row['fixed'] ? null : 1 === $row['fixed'],
            (string) $row['reason'],
        );
    }
}
