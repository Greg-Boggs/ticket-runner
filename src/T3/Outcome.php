<?php

declare(strict_types=1);

namespace App\T3;

final readonly class Outcome
{
    /**
     * @param array<string, mixed>|null $result only set when the agent completed
     */
    public function __construct(
        public OutcomeKind $kind,
        public ?string $threadId = null,
        public ?array $result = null,
        public string $message = '',
    ) {
    }
}
