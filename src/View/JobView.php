<?php

declare(strict_types=1);

namespace App\View;

/**
 * One agent job, in the words the page uses.
 */
final readonly class JobView
{
    /**
     * @param list<string> $result what came of it, one paragraph each
     */
    private function __construct(
        public int $id,
        public string $step,
        public int $attempt,
        public string $agent,
        public string $model,
        public ?string $effort,
        public string $prompt,
        public ?string $outcome,
        public array $result,
        public \DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $endedAt,
        public bool $hasChat,
        public bool $isLimited,
        public ?\DateTimeImmutable $limitResetsAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $job
     */
    public static function from(array $job): self
    {
        return new self(
            id: (int) $job['id'],
            step: self::words((string) $job['step']),
            attempt: (int) $job['attempt'],
            agent: (string) $job['agent'],
            model: (string) $job['model'],
            effort: null === $job['effort'] ? null : (string) $job['effort'],
            prompt: (string) $job['prompt'],
            outcome: null === $job['outcome'] ? null : self::words((string) $job['outcome']),
            result: self::result((array) json_decode((string) $job['result'], true)),
            startedAt: new \DateTimeImmutable((string) $job['started_at']),
            endedAt: null === $job['ended_at'] ? null : new \DateTimeImmutable((string) $job['ended_at']),
            // A job that ended without a thread never reached an agent.
            hasChat: null !== $job['thread'] || null === $job['ended_at'],
            isLimited: null !== $job['limited_at'],
            limitResetsAt: null === $job['limit_resets_at'] ? null : new \DateTimeImmutable((string) $job['limit_resets_at']),
        );
    }

    public static function words(string $value): string
    {
        return str_replace('_', ' ', $value);
    }

    /**
     * @param array<mixed> $result
     *
     * @return list<string>
     */
    private static function result(array $result): array
    {
        $lines = [];
        foreach (['summary' => '%s', 'undone' => 'Not done: %s', 'reason' => '%s', 'message' => '%s'] as $name => $format) {
            if (\is_string($result[$name] ?? null) && '' !== trim($result[$name])) {
                $lines[] = \sprintf($format, trim($result[$name]));
            }
        }
        if (\is_array($result['findings'] ?? null)) {
            $lines[] = match ($count = \count($result['findings'])) {
                0 => 'Found no problems.',
                1 => 'Found 1 problem.',
                default => \sprintf('Found %d problems.', $count),
            };
        }
        if (\is_array($result['answers'] ?? null)) {
            $fixed = \count(array_filter($result['answers'], static fn (mixed $answer): bool => \is_array($answer) && true === ($answer['fixed'] ?? null)));
            $lines[] = \sprintf('Fixed %d of %d findings.', $fixed, \count($result['answers']));
        }

        return $lines;
    }
}
