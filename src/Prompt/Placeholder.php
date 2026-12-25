<?php

declare(strict_types=1);

namespace App\Prompt;

use App\Runner\AgentStep;

/**
 * What a prompt can leave open, for the app to fill in when it sends it. In the text it is written in square brackets.
 */
enum Placeholder: string
{
    case Plan = 'plan';
    case Epic = 'epic';
    case EpicText = 'epic text';
    case AllEpics = 'all epics';
    case Computer = 'computer';
    case Ticket = 'ticket';
    case TicketText = 'ticket text';
    case Work = 'work';
    case Repository = 'repository';
    case Branch = 'branch';
    case MainBranch = 'main branch';
    case Pr = 'PR';
    case Commit = 'commit';
    case TestLog = 'test log';
    case Findings = 'findings';

    /**
     * @return list<self>
     */
    public static function in(AgentStep $step): array
    {
        $always = [self::Ticket, self::TicketText];
        $names = [self::Repository, self::Branch, self::MainBranch];

        return match ($step) {
            AgentStep::Docs => [self::Plan, self::Ticket, ...$names],
            AgentStep::Epics => [self::Repository, self::MainBranch, self::Plan],
            AgentStep::Tickets => [self::Epic, self::EpicText, self::AllEpics, self::Computer, self::Repository, self::MainBranch, self::Plan],
            AgentStep::Build => [...$always, ...$names],
            AgentStep::FixTests => [self::Pr, self::TestLog, ...$always, ...$names, self::Commit],
            AgentStep::Review, AgentStep::FixConflict => [self::Pr, ...$always, ...$names, self::Commit],
            AgentStep::Report => [self::Work, self::Repository, self::MainBranch, self::Plan],
            AgentStep::FixReview => [self::Pr, self::Findings, ...$always, ...$names, self::Commit],
        };
    }

    public function written(): string
    {
        return '['.$this->value.']';
    }

    /**
     * What it becomes, for the person who writes the prompt.
     */
    public function help(): string
    {
        return match ($this) {
            self::Plan => 'Your plan, the whole text',
            self::Epic => 'The epic’s number, such as #12',
            self::EpicText => 'The epic’s title and full text',
            self::AllEpics => 'Every epic with the tickets it has so far',
            self::Computer => 'The operating system and the commands on this computer',
            self::Ticket => 'The ticket’s number, such as #289',
            self::TicketText => 'The ticket’s title and full text',
            self::Work => 'Every ticket, with what its agent said about it',
            self::Repository => 'The repository’s name',
            self::Branch => 'The ticket’s branch',
            self::MainBranch => 'The branch that PRs merge into',
            self::Pr => 'The PR’s number, such as #351',
            self::Commit => 'The PR’s latest commit',
            self::TestLog => 'The logs of the checks that failed',
            self::Findings => 'The review’s findings, with numbers',
        };
    }
}
