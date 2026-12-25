<?php

declare(strict_types=1);

namespace App\Ticket;

/**
 * Decides what happens to a ticket next. It has no side effects: the runner carries out the action.
 */
final class TicketMachine
{
    public function next(TicketProgress $now, TicketEvent $event, TicketRules $rules): Step
    {
        return match ($now->state) {
            TicketState::Waiting => match ($event) {
                TicketEvent::Started => $this->enter($now, TicketState::Building),
                TicketEvent::BeganAfterDocs => $this->enter($now, TicketState::Done),
                TicketEvent::YouSkipped => $this->enter($now, TicketState::Skipped),
                default => throw new InvalidTransition($now->state, $event),
            },
            TicketState::Building => match ($event) {
                TicketEvent::PrOpened => $this->enter($now, TicketState::Testing),
                default => $this->agentStopped($now, $event),
            },
            TicketState::Testing => match ($event) {
                TicketEvent::TestsPassed => $this->afterTests($now, $rules),
                TicketEvent::NoTestsFound => $rules->allowNoTests
                    ? $this->afterTests($now, $rules)
                    : $this->stuck($now, StuckReason::NoTests),
                TicketEvent::TestsFailed => $this->fixTests($now, $rules),
                TicketEvent::TestsNeverFinished => $this->stuck($now, StuckReason::TestsNeverFinished),
                TicketEvent::OtherFilesChanged => $this->stuck($now, StuckReason::NotOnlyDocs),
                // Someone closed the PR while its tests ran.
                TicketEvent::PrMissing => $this->stuck($now, StuckReason::PrMissing),
                default => throw new InvalidTransition($now->state, $event),
            },
            TicketState::FixingTests => match ($event) {
                TicketEvent::FixPushed => $this->enter($now, TicketState::Testing),
                TicketEvent::FixHadNoCommit => $this->fixTests($now, $rules),
                TicketEvent::FailureNotOurs => $this->stuck($now, StuckReason::FailureNotOurs),
                default => $this->agentStopped($now, $event),
            },
            TicketState::Reviewing => match ($event) {
                TicketEvent::ReviewFoundNothing => $this->readyOrMerge($this->with($now, reviewed: true), $rules),
                // Only tested code is reviewed.
                TicketEvent::HeadMoved => $this->enter($now, TicketState::Testing),
                TicketEvent::ReviewFoundProblems => $this->enter($this->with($now, reviewed: true), TicketState::FixingReview),
                default => $this->agentStopped($now, $event),
            },
            TicketState::FixingReview => match ($event) {
                TicketEvent::FindingsAnswered => $this->enter($now, TicketState::Testing),
                default => $this->agentStopped($now, $event),
            },
            TicketState::ReadyForYou => match ($event) {
                TicketEvent::YouApproved => $this->enter($now, TicketState::Merging),
                // More work, so it gets fresh attempts.
                TicketEvent::YouSentNotes => $this->enter(new TicketProgress($now->state, $now->reviewed), TicketState::FixingReview),
                TicketEvent::YouSkipped => $this->enter($now, TicketState::Skipped),
                default => throw new InvalidTransition($now->state, $event),
            },
            TicketState::Merging => match ($event) {
                // Only a merge makes the worktree safe to remove. Skipped tickets may hold unmerged work.
                TicketEvent::Merged => new Step($this->enter($now, TicketState::Done)->progress, TicketAction::CleanUp),
                TicketEvent::HeadMoved => $this->enter($now, TicketState::Testing),
                TicketEvent::Conflicted => $this->fixConflict($now, $rules),
                TicketEvent::MergeRefused => $this->stuck($now, StuckReason::MergeRefused),
                TicketEvent::PrMissing => $this->stuck($now, StuckReason::PrMissing),
                default => throw new InvalidTransition($now->state, $event),
            },
            TicketState::FixingConflict => match ($event) {
                TicketEvent::FixPushed => $this->enter($now, TicketState::Testing),
                TicketEvent::FixHadNoCommit => $this->fixConflict($now, $rules),
                default => $this->agentStopped($now, $event),
            },
            TicketState::Stuck => match ($event) {
                TicketEvent::YouRetried => $this->retry($now, false),
                TicketEvent::YouSentNotes => $this->retry($now, true),
                TicketEvent::YouSkipped => $this->enter($now, TicketState::Skipped),
                TicketEvent::YouFinishedByHand => $this->enter($now, TicketState::Done),
                default => throw new InvalidTransition($now->state, $event),
            },
            TicketState::Done, TicketState::Skipped => throw new InvalidTransition($now->state, $event),
        };
    }

    private function afterTests(TicketProgress $now, TicketRules $rules): Step
    {
        return $now->reviewed ? $this->readyOrMerge($now, $rules) : $this->enter($now, TicketState::Reviewing);
    }

    private function readyOrMerge(TicketProgress $now, TicketRules $rules): Step
    {
        return $this->enter($now, $rules->stopAtEachPr ? TicketState::ReadyForYou : TicketState::Merging);
    }

    private function fixTests(TicketProgress $now, TicketRules $rules): Step
    {
        if ($now->testFixes >= $rules->maxTestFixes) {
            return $this->stuck($now, StuckReason::TestsKeepFailing, TicketState::FixingTests);
        }

        return $this->enter($this->with($now, testFixes: $now->testFixes + 1), TicketState::FixingTests);
    }

    private function fixConflict(TicketProgress $now, TicketRules $rules): Step
    {
        if ($now->conflictFixes >= $rules->maxConflictFixes) {
            return $this->stuck($now, StuckReason::ConflictKeepsReturning, TicketState::FixingConflict);
        }

        return $this->enter($this->with($now, conflictFixes: $now->conflictFixes + 1), TicketState::FixingConflict);
    }

    private function agentStopped(TicketProgress $now, TicketEvent $event): Step
    {
        return $this->stuck($now, match ($event) {
            TicketEvent::AgentAskedQuestion => StuckReason::AgentAskedQuestion,
            TicketEvent::AgentTimedOut => StuckReason::AgentTimedOut,
            TicketEvent::AgentFailed => StuckReason::AgentFailed,
            TicketEvent::AgentStayedLimited => StuckReason::UsageLimit,
            // Someone closed the PR while the agent worked.
            TicketEvent::PrMissing => StuckReason::PrMissing,
            default => throw new InvalidTransition($now->state, $event),
        });
    }

    /**
     * Goes back to where the ticket got stuck with fresh attempts. A review that already happened still counts.
     * No agent works on the tests or the merge, so there your notes go to the one that built the ticket.
     */
    private function retry(TicketProgress $now, bool $withNotes): Step
    {
        $state = $now->stuckIn ?? throw new \LogicException('A stuck ticket always records where it got stuck.');
        if ($withNotes && \in_array($state, [TicketState::Testing, TicketState::Merging], true)) {
            $state = TicketState::FixingReview;
        }

        return $this->enter(new TicketProgress(
            state: $state,
            reviewed: $now->reviewed,
            testFixes: TicketState::FixingTests === $state ? 1 : 0,
            conflictFixes: TicketState::FixingConflict === $state ? 1 : 0,
        ), $state);
    }

    private function stuck(TicketProgress $now, StuckReason $reason, ?TicketState $in = null): Step
    {
        return new Step(
            new TicketProgress(TicketState::Stuck, $now->reviewed, $now->testFixes, $now->conflictFixes, $reason, $in ?? $now->state),
            TicketAction::AskForHelp,
        );
    }

    private function with(TicketProgress $now, ?bool $reviewed = null, ?int $testFixes = null, ?int $conflictFixes = null): TicketProgress
    {
        return new TicketProgress(
            $now->state,
            $reviewed ?? $now->reviewed,
            $testFixes ?? $now->testFixes,
            $conflictFixes ?? $now->conflictFixes,
            $now->stuckReason,
            $now->stuckIn,
        );
    }

    private function enter(TicketProgress $now, TicketState $state): Step
    {
        return new Step(
            new TicketProgress($state, $now->reviewed, $now->testFixes, $now->conflictFixes),
            match ($state) {
                TicketState::Building => TicketAction::StartBuild,
                TicketState::Testing => TicketAction::WaitForTests,
                TicketState::FixingTests => TicketAction::SendTestLogs,
                TicketState::Reviewing => TicketAction::StartReview,
                TicketState::FixingReview => TicketAction::SendFindings,
                TicketState::ReadyForYou => TicketAction::StopForYou,
                TicketState::Merging => TicketAction::Merge,
                TicketState::FixingConflict => TicketAction::SendConflict,
                TicketState::Waiting, TicketState::Done, TicketState::Skipped => TicketAction::Nothing,
                TicketState::Stuck => throw new \LogicException('Use stuck(), which needs a reason.'),
            },
        );
    }
}
