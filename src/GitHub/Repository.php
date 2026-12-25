<?php

declare(strict_types=1);

namespace App\GitHub;

/**
 * A repository, together with the account that this project uses to reach it.
 */
final readonly class Repository
{
    public function __construct(
        public string $name,
        public string $account,
    ) {
        if (1 !== preg_match('~^[\w.-]+/[\w.-]+$~D', $name)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a repository name like owner/name.', $name));
        }
    }
}
