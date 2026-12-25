<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class FailedCheck
{
    public function __construct(
        public string $name,
        public string $url,
        /** Only checks from GitHub Actions have a log that can be read. */
        public ?int $actionsJob,
    ) {
    }
}
