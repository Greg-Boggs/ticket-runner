<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class Merge
{
    public function __construct(
        public MergeResult $result,
        public string $message = '',
    ) {
    }
}
