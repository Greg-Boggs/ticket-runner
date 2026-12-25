<?php

declare(strict_types=1);

namespace App\Go;

use App\GitHub\CheckState;

/**
 * The last time Go reached its stopping point, and what is to be reviewed there.
 */
final readonly class Stop
{
    public function __construct(
        public int $projectId,
        public StopAt $kind,
        /** Zero stands for the tickets without an epic. Null if the review is about something else. */
        public ?int $epic,
        public ?int $ticketId,
        public string $commit,
        public int $change,
        public \DateTimeImmutable $at,
        /** What GitHub said about the tests on exactly this commit. Null if it has not said anything yet. */
        public ?CheckState $tests,
        public ?\DateTimeImmutable $askedAt,
    ) {
    }

    /**
     * Whether nobody has pressed Go since.
     */
    public function isNow(GoState $state): bool
    {
        return !$state->going && $state->change === $this->change;
    }
}
