<?php

declare(strict_types=1);

namespace App\Storage;

use App\Setup\Problem;
use App\Setup\Readiness;

/**
 * Keeps what the last look at t3 and gh found, so that a page does not have to wait for them.
 */
final readonly class ReadyStore
{
    public function __construct(private Database $database)
    {
    }

    public function last(): ?Readiness
    {
        $found = json_decode((string) ($this->database->select('SELECT found FROM ready')[0]['found'] ?? ''), true);
        if (!\is_array($found)) {
            return null;
        }
        $problems = [];
        foreach (\is_array($found['problems'] ?? null) ? $found['problems'] : [] as $problem) {
            if (\is_array($problem) && \is_string($problem['text'] ?? null) && \is_string($problem['command'] ?? null)) {
                $problems[] = new Problem($problem['text'], $problem['command']);
            }
        }

        return new Readiness($problems, self::texts($found['warnings'] ?? null), self::texts($found['accounts'] ?? null));
    }

    /**
     * Whether it is time to look again. Only one of the pages that ask at the same time gets a yes.
     */
    public function claim(int $now, int $seconds): bool
    {
        // A clock that was set back must not stop it from looking.
        return 1 === $this->database->run('UPDATE ready SET looked_at = :now WHERE looked_at <= :before OR looked_at > :now', ['now' => $now, 'before' => $now - $seconds]);
    }

    public function save(Readiness $readiness): void
    {
        $this->database->run('UPDATE ready SET found = :found', ['found' => json_encode($readiness, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $values): array
    {
        return array_values(array_filter(\is_array($values) ? $values : [], is_string(...)));
    }
}
