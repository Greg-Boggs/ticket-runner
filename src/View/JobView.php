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
     * @param string|null  $answer everything the agent returned, if the result leaves some of it out
     * @param string|null  $took   without the time it waited for a usage limit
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
        public ?string $answer,
        public \DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $endedAt,
        public ?string $took,
        public ?string $waited,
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
        $result = (array) json_decode((string) $job['result'], true);
        $startedAt = new \DateTimeImmutable((string) $job['started_at']);
        $endedAt = null === $job['ended_at'] ? null : new \DateTimeImmutable((string) $job['ended_at']);
        $waited = (int) $job['paused_seconds'];
        if (null !== $endedAt && null !== $job['limited_at']) {
            // The app gave up while the agent was still limited.
            $waited += $endedAt->getTimestamp() - (new \DateTimeImmutable((string) $job['limited_at']))->getTimestamp();
        }

        return new self(
            id: (int) $job['id'],
            step: self::words((string) $job['step']).(null === $job['epic'] ? '' : ' of epic #'.$job['epic']),
            attempt: (int) $job['attempt'],
            agent: (string) $job['agent'],
            model: (string) $job['model'],
            effort: null === $job['effort'] ? null : (string) $job['effort'],
            prompt: (string) $job['prompt'],
            outcome: null === $job['outcome'] ? null : self::words((string) $job['outcome']),
            result: self::result($result),
            answer: isset($result['findings']) || isset($result['answers']) || isset($result['epics']) || isset($result['tickets'])
                ? json_encode($result, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)
                : null,
            startedAt: $startedAt,
            endedAt: $endedAt,
            took: null === $endedAt ? null : self::duration(max(0, $endedAt->getTimestamp() - $startedAt->getTimestamp() - $waited)),
            waited: 0 === $waited ? null : self::duration($waited),
            // A job that ended without a thread never reached an agent.
            hasChat: null !== $job['thread'] || null === $job['ended_at'],
            isLimited: null !== $job['limited_at'] && null === $endedAt,
            limitResetsAt: null === $job['limit_resets_at'] ? null : new \DateTimeImmutable((string) $job['limit_resets_at']),
        );
    }

    public static function words(string $value): string
    {
        return str_replace('_', ' ', $value);
    }

    private static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => $seconds.' s',
            $seconds < 3600 => intdiv($seconds, 60).' min',
            default => intdiv($seconds, 3600).' h '.intdiv($seconds % 3600, 60).' min',
        };
    }

    /**
     * @param array<mixed> $result
     *
     * @return list<string>
     */
    private static function result(array $result): array
    {
        $lines = [];
        foreach (['summary' => '%s', 'try' => 'Try it: %s', 'undone' => 'Not done: %s', 'reason' => '%s', 'message' => '%s'] as $name => $format) {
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
        if (\is_array($result['epics'] ?? null)) {
            $lines[] = 1 === \count($result['epics']) ? 'Wrote 1 epic.' : \sprintf('Wrote %d epics.', \count($result['epics']));
        }
        if (\is_array($result['tickets'] ?? null)) {
            $lines[] = 1 === \count($result['tickets']) ? 'Wrote 1 ticket.' : \sprintf('Wrote %d tickets.', \count($result['tickets']));
        }
        if (\is_array($result['answers'] ?? null)) {
            $fixed = \count(array_filter($result['answers'], static fn (mixed $answer): bool => \is_array($answer) && true === ($answer['fixed'] ?? null)));
            $lines[] = \sprintf('Fixed %d of %d findings.', $fixed, \count($result['answers']));
        }

        return $lines;
    }
}
