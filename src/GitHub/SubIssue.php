<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class SubIssue
{
    /**
     * @param list<string> $openBlockers ready to show, such as "#12", or "owner/name#12" for another repository
     */
    public function __construct(
        public int $number,
        public string $title,
        /** Null if the account is gone. */
        public ?string $author,
        public array $openBlockers = [],
    ) {
    }
}
