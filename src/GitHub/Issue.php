<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class Issue
{
    /**
     * @param list<string> $labels
     * @param list<int>    $openBlockers numbers of the issues that block this one and are not closed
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
