<?php

declare(strict_types=1);

namespace App\Go;

/**
 * The step that a project starts with. You choose it before the first Go, because some of the work may be done already.
 */
enum StartAt: string
{
    case Docs = 'docs';
    case Epics = 'epics';
    case Tickets = 'tickets';

    /** The tickets are on GitHub. You choose them on a page of their own, so Go only takes you there. */
    case Build = 'build';
    case Report = 'report';

    public function label(): string
    {
        return match ($this) {
            self::Docs => 'Write the docs',
            self::Epics => 'Create epics',
            self::Tickets => 'Create tickets',
            self::Build => 'Build tickets',
            self::Report => 'Write the report',
        };
    }

    /** @return non-empty-list<StopAt> */
    public function stops(): array
    {
        return match ($this) {
            self::Epics => [StopAt::EpicsCreated],
            self::Tickets => [StopAt::NextEpicTicketed, StopAt::AllEpicsTicketed],
            self::Report => [StopAt::Project],
            self::Docs, self::Build => StopAt::building(),
        };
    }

    /**
     * The title of the ticket that stands for the whole project. Its page has the chats of the steps that are about all of it.
     */
    public function ticket(): string
    {
        return match ($this) {
            self::Docs => 'Write the project docs from the plan',
            self::Epics => 'Create epics from the docs',
            self::Tickets => 'Create the tickets of the epics',
            self::Report => 'Write a report on the project',
            self::Build => throw new \LogicException('The tickets are there already.'),
        };
    }

    /**
     * What the pages call the part of the queue with that ticket.
     */
    public function part(): string
    {
        return self::Docs === $this ? 'Project docs' : 'The whole project';
    }
}
