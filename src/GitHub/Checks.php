<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class Checks
{
    /**
     * @param list<FailedCheck> $failed
     */
    public function __construct(
        public CheckState $state,
        public array $failed = [],
    ) {
    }
}
