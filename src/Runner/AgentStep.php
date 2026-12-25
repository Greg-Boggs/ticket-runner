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
    case Build = 'build';
    case FixTests = 'fix_tests';
    case Review = 'review';
    case FixReview = 'fix_review';
    case FixConflict = 'fix_conflict';

    public function label(): string
    {
        return match ($this) {
            self::Docs => 'Write the docs',
            self::Epics => 'Create the epics',
            self::Build => 'Do the ticket',
            self::FixTests => 'Fix the tests',
            self::Review => 'Review the PR',
            self::FixReview => 'Fix the review',
            self::FixConflict => 'Fix a merge conflict',
        };
    }

    /**
     * Whether the step continues in the thread that built the ticket.
     */
    public function carriesOn(): bool
    {
        return match ($this) {
            self::FixTests, self::FixReview, self::FixConflict => true,
            self::Docs, self::Epics, self::Build, self::Review => false,
        };
    }

    /**
     * Whether the step is done once for the project. The ticket for the docs stands for it.
     */
    public function isAboutProject(): bool
    {
        return self::Docs === $this || self::Epics === $this;
    }

    /**
     * Whether the step uses the agent of the build step as long as you choose no other.
     */
    public function followsBuild(): bool
    {
        return $this->carriesOn() || $this->isAboutProject();
    }
}
