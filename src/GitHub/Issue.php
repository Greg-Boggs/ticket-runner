<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class Issue
{
    /**
     * @param list<string> $labels
     * @param list<string> $openBlockers the issues that block this one and are not closed, such as "#12", or "owner/name#12" for another repository
     */
    public function __construct(
        public int $number,
        public string $title,
        public string $body,
        public bool $isOpen,
        public array $labels,
        public ?int $parent,
        public array $openBlockers,
    ) {
    }
}
