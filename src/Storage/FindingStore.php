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
            static fn (array $row): Finding => new Finding(
                (int) $row['number'],
                (string) $row['severity'],
                (string) $row['file'],
                (string) $row['problem'],
                null === $row['fixed'] ? null : 1 === $row['fixed'],
                (string) $row['reason'],
            ),
            $this->database->select('SELECT * FROM finding WHERE ticket_id = :ticket ORDER BY number', ['ticket' => $ticketId]),
        );
    }
}
