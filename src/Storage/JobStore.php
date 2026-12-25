<?php

declare(strict_types=1);

namespace App\Storage;

use Psr\Clock\ClockInterface;

/**
 * One row for each time an agent was asked to do something. Finished rows are never changed.
 */
final readonly class JobStore
{
    public function __construct(private Database $database, private ClockInterface $clock)
    {
    }

    public function start(int $ticketId, string $step, int $attempt, string $prompt, string $agent, string $model, ?string $effort, ?string $commit = null, ?string $thread = null, ?int $runs = null): int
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
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
