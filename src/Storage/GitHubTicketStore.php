<?php

declare(strict_types=1);

namespace App\Storage;

use App\GitHub\ListedTicket;

/**
 * Keeps which tickets a project had on GitHub at the last look, so that a page does not have to wait for GitHub.
 */
final readonly class GitHubTicketStore
{
    public function __construct(private Database $database)
    {
    }

    /**
     * Whether it is time to look again. Only one of the pages that ask at the same time gets a yes.
     */
    public function claim(int $projectId, int $now, int $seconds): bool
    {
        // A clock that was set back must not stop it from looking.
        return 1 === $this->database->run(
            'UPDATE project SET github_looked_at = :now WHERE id = :id AND (github_looked_at <= :before OR github_looked_at > :now)',
            ['id' => $projectId, 'now' => $now, 'before' => $now - $seconds],
        );
    }

    /**
     * @param list<ListedTicket> $tickets
     */
    public function save(int $projectId, array $tickets): void
    {
        $this->database->run('UPDATE project SET github_tickets = :tickets, github_problem = NULL WHERE id = :id', [
            'id' => $projectId,
            'tickets' => json_encode($tickets, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
    }

    /**
     * What an earlier look found stays.
     */
    public function saveProblem(int $projectId, string $problem): void
    {
        $this->database->run('UPDATE project SET github_problem = :problem WHERE id = :id', ['id' => $projectId, 'problem' => $problem]);
    }

    public function problem(int $projectId): ?string
    {
        $problem = $this->database->select('SELECT github_problem FROM project WHERE id = :id', ['id' => $projectId])[0]['github_problem'] ?? null;

        return null === $problem ? null : (string) $problem;
    }

    /**
     * @return list<ListedTicket>|null null if no look has worked yet
     */
    public function tickets(int $projectId): ?array
    {
        $rows = json_decode((string) ($this->database->select('SELECT github_tickets FROM project WHERE id = :id', ['id' => $projectId])[0]['github_tickets'] ?? ''), true);
        if (!\is_array($rows)) {
            return null;
        }
        $tickets = [];
        foreach ($rows as $row) {
            if (\is_array($row) && \is_int($row['number'] ?? null) && \is_string($row['title'] ?? null) && \is_bool($row['isOpen'] ?? null)) {
                $tickets[] = new ListedTicket($row['number'], $row['title'], $row['isOpen']);
            }
        }

        return $tickets;
    }
}
