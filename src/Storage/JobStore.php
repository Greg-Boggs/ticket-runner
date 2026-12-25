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

    public function start(int $ticketId, string $step, int $attempt, string $prompt, string $agent, string $model, ?string $effort): int
    {
        return $this->database->insert('job', [
            'ticket_id' => $ticketId,
            'step' => $step,
            'attempt' => $attempt,
            'prompt' => $prompt,
            'agent' => $agent,
            'model' => $model,
            'effort' => $effort,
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

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
