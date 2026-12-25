<?php

declare(strict_types=1);

namespace App\Setup;

/**
 * Something on this computer that you have to fix before agents can work, and how.
 */
final readonly class Problem
{
    public function __construct(
        public string $text,
        public string $command,
    ) {
    }
}
