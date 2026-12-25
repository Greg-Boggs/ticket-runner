<?php

declare(strict_types=1);

namespace App\Project;

final class InvalidProject extends \RuntimeException
{
    /**
     * @param non-empty-array<'name'|'repository'|'folder'|'account', string> $problems by field
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode("\n", $problems));
    }
}
