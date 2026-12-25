<?php

declare(strict_types=1);

namespace App\Go;

/**
 * A step that a new project can start with, and what the sentence under the button says for each stopping point.
 */
final readonly class GoStart
{
    /**
     * @param array<value-of<StopAt>, string> $sentences
     */
    public function __construct(
        public StartAt $startAt,
        public array $sentences,
    ) {
    }
}
