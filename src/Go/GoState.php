<?php

declare(strict_types=1);

namespace App\Go;

final readonly class GoState
{
    /**
     * @param list<string> $problems why the runner could not go on last time
     */
    public function __construct(
        public bool $going,
        public StopAt $stopAt,
        public ?int $epic,
        public int $change,
        public bool $busy,
        public array $problems,
        public ?int $ticket = null,
    ) {
    }
}
