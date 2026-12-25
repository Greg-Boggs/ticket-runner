<?php

declare(strict_types=1);

namespace App\GitHub;

enum PullRequestState: string
{
    case Open = 'OPEN';
    case Closed = 'CLOSED';
    case Merged = 'MERGED';
}
