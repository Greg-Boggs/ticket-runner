<?php

declare(strict_types=1);

namespace App\Storage;

use App\Runner\AgentStep;
use Psr\Clock\ClockInterface;

/**
 * One row for each time an agent was asked to do something. Finished rows are never changed.
 */
final readonly class JobStore
{
    public function __construct(private Database $database, private ClockInterface $clock)
    {
    }

    public function start(int $ticketId, string $step, int $attempt, string $prompt, string $agent, string $model, ?string $effort, ?string $commit = null, ?string $thread = null, ?int $runs = null, ?int $epic = null): int
    {
        return $this->database->insert('job', [
            'ticket_id' => $ticketId,
            'step' => $step,
            'attempt' => $attempt,
            'prompt' => $prompt,
            'agent' => $agent,
            'model' => $model,
            'effort' => $effort,
            'thread' => $thread,
            'visit' => $this->visit($ticketId),
            'commit_before' => $commit,
            'runs_before' => $runs,
            'epic' => $epic,
            'started_at' => $this->now(),
        ]);
    }

    public function useThread(int $jobId, string $thread): void
    {
        $this->changeOpenJob('UPDATE job SET thread = :thread WHERE id = :id AND ended_at IS NULL', ['id' => $jobId, 'thread' => $thread]);
    }

    /**
     * @param array<mixed>|null $result
     */
    public function finish(int $jobId, string $outcome, ?array $result): void
    {
        $this->changeOpenJob('UPDATE job SET outcome = :outcome, result = :result, ended_at = :now WHERE id = :id AND ended_at IS NULL', [
            'id' => $jobId,
            'outcome' => $outcome,
            'result' => null === $result ? null : json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            'now' => $this->now(),
        ]);
    }

    /**
     * Notes that the agent is waiting for a usage limit.
     */
    public function pause(int $jobId, int $run, \DateTimeImmutable $since, ?\DateTimeImmutable $resetsAt): void
    {
        $this->changeOpenJob('UPDATE job SET limited_run = :run, limited_at = :since, limit_resets_at = :resets WHERE id = :id AND ended_at IS NULL', [
            'id' => $jobId,
            'run' => $run,
            'since' => self::format($since),
            'resets' => null === $resetsAt ? null : self::format($resetsAt),
        ]);
    }

    /**
     * Notes that the agent carried on, and how long it has waited in total.
     */
    public function unpause(int $jobId, int $pausedSeconds): void
    {
        $this->changeOpenJob('UPDATE job SET limited_at = NULL, limit_resets_at = NULL, paused_seconds = :paused WHERE id = :id AND ended_at IS NULL', [
            'id' => $jobId,
            'paused' => $pausedSeconds,
        ]);
    }

    /**
     * @return array<string, scalar|null>
     */
    public function get(int $jobId): array
    {
        return $this->database->select('SELECT * FROM job WHERE id = :id', ['id' => $jobId])[0] ?? throw new \OutOfBoundsException(\sprintf('There is no job with id %d.', $jobId));
    }

    /**
     * The step's last job, if the ticket has not moved on since it started.
     *
     * @return array<string, scalar|null>|null
     */
    public function current(int $ticketId, string $step): ?array
    {
        return $this->database->select(
            'SELECT * FROM job WHERE ticket_id = :ticket AND step = :step AND visit = :visit ORDER BY id DESC LIMIT 1',
            ['ticket' => $ticketId, 'step' => $step, 'visit' => $this->visit($ticketId)],
        )[0] ?? null;
    }

    /**
     * @return list<array<string, scalar|null>> oldest first
     */
    public function forTicket(int $ticketId): array
    {
        return $this->database->select('SELECT * FROM job WHERE ticket_id = :ticket ORDER BY id', ['ticket' => $ticketId]);
    }

    /**
     * The ticket's last job that an agent really got.
     *
     * @return array<string, scalar|null>|null
     */
    public function last(int $ticketId, ?string $step = null): ?array
    {
        return $this->database->select(
            "SELECT * FROM job WHERE ticket_id = :ticket AND step = COALESCE(:step, step) AND COALESCE(outcome, '') NOT IN ('never_started', 'refused') ORDER BY id DESC LIMIT 1",
            ['ticket' => $ticketId, 'step' => $step],
        )[0] ?? null;
    }

    /**
     * The last job of every other ticket, if its agent could still be at work: the app gave up on it, or never heard back.
     *
     * @return list<array<string, scalar|null>>
     */
    public function unsettled(int $ticketId): array
    {
        return $this->database->select(
            "SELECT * FROM job WHERE ticket_id <> :ticket AND id IN (SELECT MAX(id) FROM job GROUP BY ticket_id)
                AND (outcome IS NULL OR outcome IN ('timed_out', 'asked_question', 'usage_limit')) ORDER BY id",
            ['ticket' => $ticketId],
        );
    }

    /**
     * The last job of each ticket in a project.
     *
     * @return array<int, array<string, scalar|null>> by the ticket's id
     */
    public function latest(int $projectId): array
    {
        $jobs = [];
        foreach ($this->database->select('SELECT * FROM job WHERE id IN (SELECT MAX(j.id) FROM job j JOIN ticket t ON t.id = j.ticket_id WHERE t.project_id = :project GROUP BY t.id)', ['project' => $projectId]) as $job) {
            $jobs[(int) $job['ticket_id']] = $job;
        }

        return $jobs;
    }

    /**
     * What the last agent that did one of the steps said about each ticket in a project, with the job's id as "job".
     *
     * @return array<int, array<mixed>> by the ticket's id
     */
    public function results(int $projectId, AgentStep ...$steps): array
    {
        $results = [];
        foreach ($this->database->select('SELECT j.id, j.ticket_id, j.step, j.result FROM job j JOIN ticket t ON t.id = j.ticket_id WHERE t.project_id = :project AND j.result IS NOT NULL ORDER BY j.id', ['project' => $projectId]) as $row) {
            if (!\in_array(AgentStep::from((string) $row['step']), $steps, true)) {
                continue;
            }
            $results[(int) $row['ticket_id']] = ['job' => (int) $row['id']] + (array) json_decode((string) $row['result'], true);
        }

        return $results;
    }

    /**
     * @param array<string, scalar|null> $values
     */
    private function changeOpenJob(string $sql, array $values): void
    {
        if (1 !== $this->database->run($sql, $values)) {
            throw new \LogicException(\sprintf('Job %s does not exist or has already finished.', $values['id'] ?? '?'));
        }
    }

    /**
     * Every change to a ticket adds a history row, so the last one stands for where the ticket is now.
     */
    private function visit(int $ticketId): int
    {
        return (int) ($this->database->select('SELECT MAX(id) AS id FROM history WHERE ticket_id = :ticket', ['ticket' => $ticketId])[0]['id'] ?? 0);
    }

    private function now(): string
    {
        return self::format($this->clock->now());
    }

    private static function format(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
