<?php

declare(strict_types=1);

namespace App\GitHub;

enum MergeResult: string
{
    case Merged = 'merged';

    /** Someone pushed after the tests ran. */
    case HeadMoved = 'head_moved';
    case Conflict = 'conflict';

    /** GitHub said no for another reason, such as a required approval. */
    case Refused = 'refused';
}
