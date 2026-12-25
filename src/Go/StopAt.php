<?php

declare(strict_types=1);

namespace App\Go;

/**
 * How far Go goes before it stops for you.
 */
enum StopAt: string
{
    case Pr = 'pr';
    case Epic = 'epic';
    case Project = 'project';

    public function label(): string
    {
        return match ($this) {
            self::Pr => 'the PR is ready for review',
            self::Epic => 'the epic is complete',
            self::Project => 'the project is complete',
        };
    }
}
