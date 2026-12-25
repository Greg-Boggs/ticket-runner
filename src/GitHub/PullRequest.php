<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class PullRequest
{
    public function __construct(
        public int $number,
        public PullRequestState $state,
        public string $commit,
        public string $url,
        /** Null while GitHub is still working it out. */
        public ?bool $hasConflict,
    ) {
    }
}
