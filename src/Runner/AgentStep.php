<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * The steps that an agent does while a ticket is worked on.
 */
enum AgentStep: string
{
    case Build = 'build';
    case FixTests = 'fix_tests';
    case Review = 'review';
    case FixReview = 'fix_review';
    case FixConflict = 'fix_conflict';
}
