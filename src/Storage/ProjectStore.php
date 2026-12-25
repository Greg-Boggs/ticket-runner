<?php

declare(strict_types=1);

namespace App\Storage;

use Psr\Clock\ClockInterface;

final readonly class ProjectStore
{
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
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ]);
    }

    /**
     * Adds a ticket to the end of the project's queue.
     */
    public function addTicket(int $projectId, int $number, string $title, ?int $epicNumber): int
    {
        return $this->database->transaction(function () use ($projectId, $number, $title, $epicNumber): int {
            $last = $this->database->select('SELECT COALESCE(MAX(position), 0) AS position FROM ticket WHERE project_id = :project', ['project' => $projectId]);

            return $this->database->insert('ticket', [
                'project_id' => $projectId,
                'number' => $number,
                'title' => $title,
                'epic_number' => $epicNumber,
                'position' => (int) ($last[0]['position'] ?? 0) + 1,
            ]);
        });
    }
}
