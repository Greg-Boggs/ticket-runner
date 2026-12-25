<?php

declare(strict_types=1);

namespace App\Runner;

use App\T3\Outcome;

/**
 * How an agent's job ended, and the commit it started from.
 */
final readonly class Work
{
    public function __construct(
        public Outcome $outcome,
        public string $commit,
    ) {
    }
}
