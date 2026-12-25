<?php

declare(strict_types=1);

namespace App\GitHub;

enum CheckState: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case Pending = 'pending';

    /** Nothing has reported. Just after a push, that can mean the checks have not been created yet. */
    case None = 'none';
}
