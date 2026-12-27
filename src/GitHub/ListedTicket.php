<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class ListedTicket
{
    public function __construct(
        public int $number,
        public string $title,
        public bool $isOpen,
    ) {
    }
}
