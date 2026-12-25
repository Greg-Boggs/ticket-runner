<?php

declare(strict_types=1);

namespace App\Runner;

final readonly class Finding
{
    public function __construct(
        public int $number,
        public string $severity,
        public string $file,
        public string $problem,
        /** Null until the building agent has answered. */
        public ?bool $fixed = null,
        public string $reason = '',
    ) {
    }
}
