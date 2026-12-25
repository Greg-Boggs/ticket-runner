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

    case EpicsCreated = 'epics-created';
    case NextEpicTicketed = 'next-epic-ticketed';
    case AllEpicsTicketed = 'all-epics-ticketed';

    /** @return non-empty-list<self> */
    public static function building(): array
    {
        return [self::Pr, self::Epic, self::Project];
    }

    public function label(): string
    {
        return match ($this) {
            self::Pr => 'the PR is ready for review',
            self::Epic => 'the epic is complete',
            self::Project => 'the project is complete',
            self::EpicsCreated => 'the epics are created',
            self::NextEpicTicketed => 'the next epic has tickets',
            self::AllEpicsTicketed => 'all epics have tickets',
        };
    }
}
