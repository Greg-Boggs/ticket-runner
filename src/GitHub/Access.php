<?php

declare(strict_types=1);

namespace App\GitHub;

final readonly class Access
{
    public function __construct(
        /** With the name spelled the way GitHub spells it. */
        public Repository $repository,
        public bool $canWrite,
    ) {
    }
}
