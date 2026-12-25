<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * The steps that an agent does.
 */
enum AgentStep: string
{
    case Docs = 'docs';
    case Epics = 'epics';
    case Tickets = 'tickets';
    case Build = 'build';
    case FixTests = 'fix_tests';
    case Review = 'review';
    case FixReview = 'fix_review';
    case FixConflict = 'fix_conflict';
    case Report = 'report';

    public function label(): string
    {
        return match ($this) {
            self::Docs => 'Write the docs',
            self::Epics => 'Create the epics',
            self::Tickets => 'Create the tickets',
            self::Build => 'Do the ticket',
            self::FixTests => 'Fix the tests',
            self::Review => 'Review the PR',
            self::FixReview => 'Fix the review',
            self::FixConflict => 'Fix a merge conflict',
            self::Report => 'Write the report',
        };
    }

    /**
     * Whether the step continues in the thread that built the ticket.
     */
    public function carriesOn(): bool
    {
        return match ($this) {
            self::FixTests, self::FixReview, self::FixConflict => true,
            self::Docs, self::Epics, self::Tickets, self::Build, self::Review, self::Report => false,
        };
    }

    /**
     * Whether the step is about the whole project. The ticket for the docs stands for it.
     */
    public function isAboutProject(): bool
    {
        return self::Docs === $this || $this->isPlanning();
    }

    /**
     * Whether the step splits up the project after its docs are merged.
     */
    public function isPlanning(): bool
    {
        return self::Epics === $this || self::Tickets === $this;
    }

    /**
     * Whether the step uses the agent of the build step as long as you choose no other.
     */
    public function followsBuild(): bool
    {
        return $this->carriesOn() || $this->isAboutProject() || self::Report === $this;
    }
}
