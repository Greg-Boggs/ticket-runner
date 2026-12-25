<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class Epic
{
    /**
     * @param list<SubIssue> $tickets the open ones, in GitHub's order
     */
    public function __construct(
        public int $number,
        public string $title,
        public array $tickets,
    ) {
    }
}
