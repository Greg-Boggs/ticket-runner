<?php

declare(strict_types=1);

namespace App\Storage;

use App\GitHub\CheckState;
use App\Go\Stop;
use App\Go\StopAt;
use Psr\Clock\ClockInterface;

final readonly class ReviewStore
{
    public function __construct(private Database $database, private ClockInterface $clock)
    {
    }

    public function save(int $projectId, StopAt $kind, string $commit, ?int $epic = null, ?int $ticketId = null): void
    {
        $this->database->run(
            'INSERT OR REPLACE INTO review (project_id, kind, epic_number, ticket_id, commit_sha, go_change, at)
             SELECT id, :kind, :epic, :ticket, :commit, go_change, :at FROM project WHERE id = :project',
            ['project' => $projectId, 'kind' => $kind->value, 'epic' => $epic, 'ticket' => $ticketId, 'commit' => $commit, 'at' => $this->now()],
        );
    }

    public function find(int $projectId): ?Stop
    {
        $row = $this->database->select('SELECT * FROM review WHERE project_id = :project', ['project' => $projectId])[0] ?? null;

        return null === $row ? null : new Stop(
            $projectId,
            StopAt::from((string) $row['kind']),
            null === $row['epic_number'] ? null : (int) $row['epic_number'],
            null === $row['ticket_id'] ? null : (int) $row['ticket_id'],
            (string) $row['commit_sha'],
            (int) $row['go_change'],
            new \DateTimeImmutable((string) $row['at']),
            null === $row['tests'] ? null : CheckState::from((string) $row['tests']),
            null === $row['asked_at'] ? null : new \DateTimeImmutable((string) $row['asked_at']),
            null === $row['summary'] ? null : (string) $row['summary'],
            null === $row['summary_problem'] ? null : (string) $row['summary_problem'],
        );
    }

    /**
     * Adds the summary of a finished project, or why there is none. If you pressed Pause meanwhile, the review is still the current one.
     */
    public function report(int $projectId, ?string $summary, ?string $problem): void
    {
        $this->database->run(
            'UPDATE review SET summary = :summary, summary_problem = :problem, go_change = (SELECT go_change FROM project WHERE id = :project) WHERE project_id = :project',
            ['project' => $projectId, 'summary' => $summary, 'problem' => $problem],
        );
    }

    public function asking(Stop $stop): void
    {
        $this->database->run('UPDATE review SET asked_at = :now WHERE project_id = :project', ['project' => $stop->projectId, 'now' => $this->now()]);
    }

    /**
     * The runner may have stopped somewhere else while GitHub was asked, so this only counts for the same commit.
     */
    public function saveTests(Stop $stop, CheckState $tests): void
    {
        $this->database->run(
            'UPDATE review SET tests = :tests WHERE project_id = :project AND commit_sha = :commit',
            ['project' => $stop->projectId, 'commit' => $stop->commit, 'tests' => $tests->value],
        );
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
