<?php

declare(strict_types=1);

namespace App\T3;

final readonly class Thread
{
    public function __construct(
        public string $id,
        public string $title,
        public ThreadStatus $status,
        public bool $hasQuestion,
        public int $runs,
        public ?string $branch,
        public ?string $worktree,
        public string $permissionMode,
        public string $link,
        public string $error = '',
        public ?\DateTimeImmutable $updatedAt = null,
        public ?\DateTimeImmutable $snoozedUntil = null,
    ) {
    }
}
