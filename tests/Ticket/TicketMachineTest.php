<?php

declare(strict_types=1);

namespace App\Tests\Ticket;

use App\Ticket\InvalidTransition;
use App\Ticket\Step;
use App\Ticket\StuckReason;
use App\Ticket\TicketAction as Action;
use App\Ticket\TicketEvent as Event;
use App\Ticket\TicketMachine;
use App\Ticket\TicketProgress;
use App\Ticket\TicketRules;
use App\Ticket\TicketState as State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TicketMachineTest extends TestCase
{
    /**
     * @return iterable<string, array{State, bool, Event, bool, State, Action}>
     */
    public static function planTable(): iterable
    {
        yield 'waiting, blockers closed' => [State::Waiting, false, Event::Started, false, State::Building, Action::StartBuild];
        yield 'the docs were there already' => [State::Waiting, false, Event::BeganAfterDocs, false, State::Done, Action::Nothing];
        yield 'building, PR exists' => [State::Building, false, Event::PrOpened, false, State::Testing, Action::WaitForTests];
        yield 'testing, first pass' => [State::Testing, false, Event::TestsPassed, false, State::Reviewing, Action::StartReview];
        yield 'testing, first pass, stopping at PRs' => [State::Testing, false, Event::TestsPassed, true, State::Reviewing, Action::StartReview];
        yield 'testing, reviewed' => [State::Testing, true, Event::TestsPassed, false, State::Merging, Action::Merge];
        yield 'testing, reviewed, stopping at PRs' => [State::Testing, true, Event::TestsPassed, true, State::ReadyForYou, Action::StopForYou];
        yield 'testing, failed' => [State::Testing, false, Event::TestsFailed, false, State::FixingTests, Action::SendTestLogs];
        yield 'fixing tests' => [State::FixingTests, false, Event::FixPushed, false, State::Testing, Action::WaitForTests];
        yield 'review is empty' => [State::Reviewing, false, Event::ReviewFoundNothing, false, State::Merging, Action::Merge];
        yield 'review is empty, stopping at PRs' => [State::Reviewing, false, Event::ReviewFoundNothing, true, State::ReadyForYou, Action::StopForYou];
        yield 'review has findings' => [State::Reviewing, false, Event::ReviewFoundProblems, false, State::FixingReview, Action::SendFindings];
        yield 'pushed to before the review' => [State::Reviewing, false, Event::HeadMoved, false, State::Testing, Action::WaitForTests];
        yield 'fixing review' => [State::FixingReview, true, Event::FindingsAnswered, false, State::Testing, Action::WaitForTests];
        yield 'you approve' => [State::ReadyForYou, true, Event::YouApproved, true, State::Merging, Action::Merge];
        yield 'you send notes' => [State::ReadyForYou, true, Event::YouSentNotes, true, State::FixingReview, Action::SendFindings];
        yield 'merged' => [State::Merging, true, Event::Merged, false, State::Done, Action::CleanUp];
        yield 'pushed to since the tests' => [State::Merging, true, Event::HeadMoved, false, State::Testing, Action::WaitForTests];
        yield 'conflict' => [State::Merging, true, Event::Conflicted, false, State::FixingConflict, Action::SendConflict];
        yield 'conflict resolved' => [State::FixingConflict, true, Event::FixPushed, false, State::Testing, Action::WaitForTests];
    }

    #[DataProvider('planTable')]
    public function testEveryRowOfThePlan(State $from, bool $reviewed, Event $event, bool $stopAtEachPr, State $to, Action $action): void
    {
        $step = (new TicketMachine())->next(new TicketProgress($from, $reviewed), $event, new TicketRules($stopAtEachPr));

        self::assertSame($to, $step->progress->state);
        self::assertSame($action, $step->action);
    }

    /**
     * @return iterable<string, array{State, Event, StuckReason}>
     */
    public static function stuckCases(): iterable
    {
        yield 'PR closed during tests' => [State::Testing, Event::PrMissing, StuckReason::PrMissing];
        yield 'tests never finish' => [State::Testing, Event::TestsNeverFinished, StuckReason::TestsNeverFinished];
        yield 'no tests' => [State::Testing, Event::NoTestsFound, StuckReason::NoTests];
        yield 'not our failure' => [State::FixingTests, Event::FailureNotOurs, StuckReason::FailureNotOurs];
        yield 'PR closed before the merge' => [State::Merging, Event::PrMissing, StuckReason::PrMissing];
        yield 'merge refused' => [State::Merging, Event::MergeRefused, StuckReason::MergeRefused];
        foreach ([State::Building, State::FixingTests, State::Reviewing, State::FixingReview, State::FixingConflict] as $state) {
            yield $state->value.' asks' => [$state, Event::AgentAskedQuestion, StuckReason::AgentAskedQuestion];
            yield $state->value.' times out' => [$state, Event::AgentTimedOut, StuckReason::AgentTimedOut];
            yield $state->value.' loses its PR' => [$state, Event::PrMissing, StuckReason::PrMissing];
            yield $state->value.' fails' => [$state, Event::AgentFailed, StuckReason::AgentFailed];
        }
    }

    #[DataProvider('stuckCases')]
    public function testStuckTicketsRecordWhyAndWhereAndRetryFromThere(State $from, Event $event, StuckReason $reason): void
    {
        $machine = new TicketMachine();
        $rules = new TicketRules(stopAtEachPr: false);
        $stuck = $machine->next(new TicketProgress($from), $event, $rules);

        self::assertSame(State::Stuck, $stuck->progress->state);
        self::assertSame($reason, $stuck->progress->stuckReason);
        self::assertSame(Action::AskForHelp, $stuck->action);

        self::assertSame($from, $machine->next($stuck->progress, Event::YouRetried, $rules)->progress->state);
        $withNotes = \in_array($from, [State::Testing, State::Merging], true) ? State::FixingReview : $from;
        self::assertSame($withNotes, $machine->next($stuck->progress, Event::YouSentNotes, $rules)->progress->state);
        self::assertEquals(new Step(new TicketProgress(State::Skipped), Action::Nothing), $machine->next($stuck->progress, Event::YouSkipped, $rules));
        self::assertEquals(new Step(new TicketProgress(State::Done), Action::Nothing), $machine->next($stuck->progress, Event::YouFinishedByHand, $rules));
    }

    public function testThreeTestFixesAreAllowedAcrossTheWholeTicket(): void
    {
        $step = $this->follow(
            Event::Started, Event::PrOpened,
            Event::TestsFailed, Event::FixPushed,
            Event::TestsFailed, Event::FixPushed, Event::TestsPassed,
            Event::ReviewFoundProblems, Event::FindingsAnswered,
            Event::TestsFailed, Event::FixPushed,
        );
        self::assertSame(State::Testing, $step->progress->state);
        self::assertSame(3, $step->progress->testFixes);

        $step = (new TicketMachine())->next($step->progress, Event::TestsFailed, new TicketRules(false));
        self::assertSame(StuckReason::TestsKeepFailing, $step->progress->stuckReason);

        $step = (new TicketMachine())->next($step->progress, Event::YouRetried, new TicketRules(false));
        self::assertSame(State::FixingTests, $step->progress->state);
        self::assertSame(1, $step->progress->testFixes, 'A retry is the first of three fresh attempts.');
        self::assertTrue($step->progress->reviewed);
    }

    public function testAFixWithoutACommitUsesUpAnAttempt(): void
    {
        $step = $this->follow(Event::Started, Event::PrOpened, Event::TestsFailed, Event::FixHadNoCommit, Event::FixHadNoCommit);
        self::assertSame(State::FixingTests, $step->progress->state);

        $step = (new TicketMachine())->next($step->progress, Event::FixHadNoCommit, new TicketRules(false));
        self::assertSame(StuckReason::TestsKeepFailing, $step->progress->stuckReason);
    }

    public function testAConflictIsStuckAfterTwoAttempts(): void
    {
        $conflict = [Event::Conflicted, Event::FixPushed, Event::TestsPassed];
        $step = $this->follow(
            Event::Started, Event::PrOpened, Event::TestsPassed, Event::ReviewFoundNothing,
            ...$conflict, ...$conflict, ...[Event::Conflicted],
        );

        self::assertSame(StuckReason::ConflictKeepsReturning, $step->progress->stuckReason);
        self::assertSame(State::FixingConflict, $step->progress->stuckIn);
    }

    public function testNoTestsCanBeAllowed(): void
    {
        $step = (new TicketMachine())->next(new TicketProgress(State::Testing), Event::NoTestsFound, new TicketRules(false, allowNoTests: true));

        self::assertSame(State::Reviewing, $step->progress->state);
    }

    /**
     * Follows every event from every reachable position, so no path can review a PR twice.
     */
    public function testNoPathStartsASecondReview(): void
    {
        $machine = new TicketMachine();
        foreach ([true, false] as $stop) {
            $rules = new TicketRules($stop, allowNoTests: true);
            $queue = [new TicketProgress()];
            $seen = [];
            while ($now = array_pop($queue)) {
                if (isset($seen[$key = serialize($now)])) {
                    continue;
                }
                $seen[$key] = true;
                foreach (Event::cases() as $event) {
                    try {
                        $step = $machine->next($now, $event, $rules);
                    } catch (InvalidTransition) {
                        continue;
                    }
                    if ($now->reviewed) {
                        self::assertNotSame(Action::StartReview, $step->action);
                        self::assertTrue($step->progress->reviewed);
                    }
                    $queue[] = $step->progress;
                }
            }
            self::assertGreaterThan(20, \count($seen));
        }
    }

    public function testAnInvalidEventIsRefused(): void
    {
        $now = new TicketProgress(State::Building);

        try {
            (new TicketMachine())->next($now, Event::Merged, new TicketRules(false));
            self::fail('Expected an exception.');
        } catch (InvalidTransition $e) {
            self::assertSame('A ticket that is "building" cannot handle "merged".', $e->getMessage());
        }
        self::assertSame(State::Building, $now->state);
    }

    public function testFinishedTicketsAcceptNothing(): void
    {
        foreach ([State::Done, State::Skipped] as $state) {
            foreach (Event::cases() as $event) {
                try {
                    (new TicketMachine())->next(new TicketProgress($state), $event, new TicketRules(false));
                    self::fail('Expected an exception.');
                } catch (InvalidTransition) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    private function follow(Event ...$events): Step
    {
        $step = new Step(new TicketProgress(), Action::Nothing);
        foreach ($events as $event) {
            $step = (new TicketMachine())->next($step->progress, $event, new TicketRules(stopAtEachPr: false));
        }

        return $step;
    }
}
