<?php

declare(strict_types=1);

namespace App\Project;

use App\GitHub\Repository;

final readonly class Project
{
    public function __construct(
        public int $id,
        public string $name,
        public Repository $repository,
        public string $folder,
    ) {
    }
}
