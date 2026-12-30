<?php

declare(strict_types=1);

namespace App\Tests\Go;

use App\GitHub\Epic;
use App\Go\GoAction;
use App\Go\GoButton;
use App\Go\GoStart;
use App\Go\StartAt;
use App\Go\StopAt;
use App\Runner\AgentStep;
use App\Runner\StepSetting;
use App\Setup\Problem;
use App\Setup\Readiness;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\GoStore;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;
use App\Storage\ReadyStore;
use App\Storage\ReviewStore;
use App\Storage\StepSettingStore;
use App\Storage\TicketStore;
use App\T3\AgentChoice;
use App\Ticket\TicketMachine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class GoButtonTest extends TestCase
{
    private string $folder;
    private Database $database;
    private GoStore $store;
    private GoButton $button;
    private ProjectStore $projects;
    private StepSettingStore $settings;
    private ReadyStore $ready;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        $this->database = new Database(new DataFolder($this->folder), __DIR__.'/../../migrations');
        $this->projects = new ProjectStore($this->database, new MockClock());
        $this->store = new GoStore($this->database);
        $this->button = new GoButton($this->database, $this->store, $this->projects, new TicketStore($this->database, new MockClock()), new TicketMachine(), $this->settings = new StepSettingStore($this->database), new ReviewStore($this->database, new MockClock()), new NoteStore($this->database), $this->ready = new ReadyStore($this->database));
        $this->projects->add('Shop', 'example/shop', '/shop', 'someone');
        $this->settings->save(1, AgentStep::Build, new StepSetting(new AgentChoice('codex', 'builder')));
        $this->settings->save(1, AgentStep::Review, new StepSetting(new AgentChoice('claudeAgent', 'reviewer')));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testItIsOffWhileSomethingIsWrong(): void
    {
        $this->projects->savePlan(1, 'A plan');
        $button = fn (): string => $this->button->bar(1)->choice(StopAt::Pr)->button;
        self::assertSame('Go', $button(), 'Nobody has looked yet.');

        $this->ready->save(new Readiness([new Problem('One.', 'a')], accounts: ['someone']));
        self::assertFalse($this->button->bar(1)->isOn);
        self::assertSame('Fix 1 problem first', $button());
        $token = $this->button->bar(1)->token;
        self::assertFalse($this->button->press(1, $token, StopAt::Pr, GoAction::Go));

        $this->ready->save(new Readiness([new Problem('One.', 'a')], accounts: ['someone-else']));
        self::assertSame('Fix 2 problems first', $button(), 'The account of the project is signed out too.');

        $this->ready->save(new Readiness(warnings: ['Untested.'], accounts: ['Someone']));
        self::assertTrue($this->button->press(1, $token, StopAt::Pr, GoAction::Go));
    }

    public function testReturningToTicketWritingDoesNotMergeAReadyPr(): void
    {
        $this->projects->addTicket(1, 11, 'Existing work', 10);
        $this->database->run("UPDATE ticket SET state = 'ready_for_you', pr_number = 12");
        $token = $this->button->bar(1)->token;
        $epics = [new Epic(20, 'New epic', [], true)];
        self::assertTrue($this->button->queueTicketWriting(1, $token, $epics));
        self::assertFalse($this->button->queueTicketWriting(1, $token, $epics));
        $bar = $this->button->bar(1);
        self::assertSame('Create tickets', $bar->choice(StopAt::NextEpicTicketed)->button);
        self::assertTrue($this->button->press(1, $bar->token, StopAt::NextEpicTicketed, GoAction::Go));
        self::assertSame('ready_for_you', $this->states());
        self::assertSame(20, $this->store->get(1)->epic);
        self::assertFalse($this->button->queueTicketWriting(1, 'going', $epics));
    }

    /**
     * Each ticket is written as epic, number, state and what blocks it.
     *
     * @return iterable<string, array{string, array{string, string, string}}>
     */
    public static function labels(): iterable
    {
        yield 'a new project' => ['10/1/waiting 20/2/waiting', ['Start epic 1', 'Start epic 1', 'Start epic 1']];
        yield 'in the middle of an epic' => ['10/1/done 10/2/waiting', ['Start #2', 'Start #2', 'Start #2']];
        yield 'an epic is complete' => ['10/1/done 10/2/skipped 20/3/waiting', ['Start epic 2', 'Start epic 2', 'Start epic 2']];
        yield 'paused' => ['10/1/fixing_tests 10/2/waiting', ['Carry on with #1', 'Carry on with #1', 'Carry on with #1']];
        yield 'paused before a merge' => ['10/1/merging 10/2/waiting', ['Merge PR #101', 'Merge PR #101', 'Merge PR #101']];
        yield 'a PR is ready' => ['10/1/ready_for_you 10/2/waiting/1', ['Merge PR #101, start #2', 'Merge PR #101, start #2', 'Merge PR #101, start #2']];
        yield 'the last PR of an epic is ready' => ['10/1/ready_for_you 20/2/waiting', ['Merge PR #101, start #2', 'Merge PR #101', 'Merge PR #101, start #2']];
        yield 'blocked tickets are not next' => ['10/1/ready_for_you 10/2/waiting/9 10/3/waiting', ['Merge PR #101, start #3', 'Merge PR #101, start #3', 'Merge PR #101, start #3']];
        yield 'everything is blocked' => ['10/1/skipped 10/2/waiting/1', ['Look again', 'Look again', 'Look again']];
        yield 'without epics' => ['0/1/waiting', ['Start #1', 'Start #1', 'Start #1']];
    }

    /**
     * @param array{string, string, string} $labels
     */
    #[DataProvider('labels')]
    public function testTheButtonSaysWhatItWillDo(string $tickets, array $labels): void
    {
        $this->tickets($tickets);
        $bar = $this->button->bar(1);
        self::assertTrue($bar->isOn);
        self::assertSame($labels, array_map(static fn (StopAt $stopAt): string => $bar->choice($stopAt)->button, StopAt::building()));
    }

    public function testTheButtonIsOffWhenThereIsNothingToDo(): void
    {
        $this->tickets('10/1/done 10/2/skipped');
        self::assertSame('Write the report', $this->button->bar(1)->choice(StopAt::Project)->button, 'The last ticket may have been skipped after Go stopped.');
        $reviews = new ReviewStore($this->database, new MockClock());
        $reviews->save(1, StopAt::Project, 'abc');
        self::assertTrue($this->button->bar(1)->isOn);
        $reviews->report(1, 'A shop.', null);
        self::assertFalse($this->button->bar(1)->isOn);
        self::assertSame('All done', $this->button->bar(1)->choice(StopAt::Pr)->button);
        self::assertFalse($this->button->press(1, $this->button->bar(1)->token, StopAt::Pr, GoAction::Go));
    }

    public function testTheButtonIsOffWithoutAgentsThatWork(): void
    {
        $this->tickets('10/1/waiting');
        $this->settings->noteProblem(1, AgentStep::Review, 'It is gone.');
        self::assertFalse($this->button->bar(1)->isOn);
        self::assertStringContainsString('The choice for "Review the PR" does not work any more. It is gone.', $this->button->bar(1)->choice(StopAt::Pr)->sentence);
        $this->settings->save(1, AgentStep::Review, new StepSetting(new AgentChoice('claudeAgent', 'other')));
        self::assertTrue($this->button->bar(1)->isOn);

        $this->settings->remove(1, AgentStep::Build);
        self::assertFalse($this->button->bar(1)->isOn);
        self::assertSame('Choose agents first', $this->button->bar(1)->choice(StopAt::Pr)->button);
    }

    public function testGoMergesOnlyThePullRequestThatThePageShowed(): void
    {
        $this->tickets('10/1/ready_for_you 10/2/waiting');
        $token = $this->button->bar(1)->token;
        self::assertSame('ready_for_you waiting', $this->states());

        self::assertTrue($this->button->press(1, $token, StopAt::Pr, GoAction::Go));
        self::assertSame('merging waiting', $this->states());

        // The runner merged it, and the next PR is ready. The old page and a second click cannot merge that one.
        $this->store->stopped(1, $this->store->get(1)->change, []);
        $this->database->run("UPDATE ticket SET state = CASE number WHEN 1 THEN 'done' ELSE 'ready_for_you' END");
        self::assertFalse($this->button->press(1, $token, StopAt::Pr, GoAction::Go));
        self::assertSame('done ready_for_you', $this->states());
    }

    public function testChangingTheStoppingPointAndPausingMergeNothing(): void
    {
        $this->tickets('10/1/testing 20/2/waiting');
        self::assertFalse($this->button->press(1, $this->button->bar(1)->token, StopAt::Pr, GoAction::Pause), 'It is not going.');
        self::assertTrue($this->button->press(1, $this->button->bar(1)->token, StopAt::Pr, GoAction::Go));
        $bar = $this->button->bar(1);
        self::assertSame('Pause', $bar->choice(StopAt::Pr)->button);
        $this->database->run("UPDATE ticket SET state = 'ready_for_you' WHERE number = 1");

        self::assertTrue($this->button->press(1, $bar->token, StopAt::Epic, GoAction::Change));
        self::assertSame([StopAt::Epic, 10], [$this->store->get(1)->stopAt, $this->store->get(1)->epic]);
        self::assertStringContainsString('every PR in epic 1 is merged', $this->button->bar(1)->choice(StopAt::Epic)->sentence);
        self::assertTrue($this->button->press(1, $bar->token, StopAt::Epic, GoAction::Pause));
        self::assertFalse($this->store->get(1)->going);
        self::assertSame('ready_for_you waiting', $this->states());
    }

    public function testTheRunnerCannotOverwriteAChoiceItHasNotSeen(): void
    {
        $this->store->go(1, StopAt::Pr, null);
        $seen = $this->store->get(1)->change;
        $this->store->go(1, StopAt::Project, null);
        $this->store->stopped(1, $seen, ['Old news.']);
        self::assertTrue($this->store->get(1)->going);
        self::assertSame([], $this->store->get(1)->problems);
    }

    public function testAPlanStartsWithTheDocs(): void
    {
        $bar = $this->button->bar(1);
        self::assertStringContainsString('page where you add it', $bar->choice(StopAt::Pr)->sentence);
        self::assertFalse($this->button->press(1, $bar->token, StopAt::Pr, GoAction::Go), 'There is no plan yet.');
        $this->projects->savePlan(1, 'A shop.');
        $bar = $this->button->bar(1);
        self::assertTrue($bar->isOn);
        self::assertSame(StartAt::cases(), array_map(static fn (GoStart $start): StartAt => $start->startAt, $bar->starts));
        self::assertStringContainsString('stops when their PR is ready', $bar->choice(StopAt::Pr)->sentence);
        self::assertStringContainsString('without waiting for you', $bar->choice(StopAt::Project)->sentence);

        self::assertTrue($this->button->press(1, $bar->token, StopAt::Pr, GoAction::Go));
        self::assertFalse($this->button->press(1, $bar->token, StopAt::Pr, GoAction::Go), 'A second click does nothing.');
        $this->store->pause(1);
        self::assertSame('Write the docs', $this->button->bar(1)->choice(StopAt::Pr)->button);
        self::assertTrue($this->button->press(1, $this->button->bar(1)->token, StopAt::Pr, GoAction::Go));
        $notes = new NoteStore($this->database);
        self::assertSame(['docs'], array_column($notes->all(1), 'kind'), 'There is one ticket for the docs, however often you start.');

        // The runner made the ticket.
        $notes->remove((int) $notes->all(1)[0]['id']);
        $this->store->pause(1);
        $this->projects->addTicket(1, 1, 'Write the project docs from the plan', null, true);
        self::assertSame('Write the docs', $this->button->bar(1)->choice(StopAt::Pr)->button);
        $this->database->run("UPDATE ticket SET state = 'ready_for_you', pr_number = 2");
        self::assertSame('Merge docs, create epics', $this->button->bar(1)->choice(StopAt::EpicsCreated)->button);
        self::assertFalse($this->button->press(1, $this->button->bar(1)->token, StopAt::Pr, GoAction::Go));
        self::assertTrue($this->button->press(1, $this->button->bar(1)->token, StopAt::EpicsCreated, GoAction::Go));
        self::assertSame('merging', $this->states());
        $this->store->pause(1);
        $this->database->run("UPDATE ticket SET state = 'done'");
        self::assertTrue($this->button->bar(1)->isOn);
        self::assertSame('Create epics', $this->button->bar(1)->choice(StopAt::EpicsCreated)->button);
        $notes->add(1, 0, 'Pay', '', NoteStore::EPIC);
        self::assertStringStartsWith('It creates the epics', $this->button->bar(1)->choice(StopAt::EpicsCreated)->sentence, 'One is still to be made.');

        $this->projects->addEpic(1, 10, 'Shop');
        self::assertSame('Create epics', $this->button->bar(1)->choice(StopAt::EpicsCreated)->button, 'One is still to be made.');
        $notes->remove((int) $notes->all(1)[0]['id']);
        $bar = $this->button->bar(1);
        self::assertTrue($bar->isOn);
        self::assertSame([StopAt::NextEpicTicketed, StopAt::AllEpicsTicketed], array_column($bar->choices, 'stopAt'));
        self::assertSame('Create tickets', $bar->choice(StopAt::NextEpicTicketed)->button);
        self::assertTrue($this->button->press(1, $bar->token, StopAt::NextEpicTicketed, GoAction::Go));
        self::assertSame(10, $this->store->get(1)->epic);
        $this->store->pause(1);

        // You chose tickets yourself.
        $this->projects->addTicket(1, 11, 'Ticket 11', 10);
        self::assertSame('Start epic 1', $this->button->bar(1)->choice(StopAt::Pr)->button, 'The docs are not an epic.');
    }

    /**
     * @return iterable<string, array{StartAt, string, string}>
     */
    public static function laterSteps(): iterable
    {
        yield 'epics' => [StartAt::Epics, 'Create epics', 'It creates the epics'];
        yield 'tickets' => [StartAt::Tickets, 'Create tickets', 'It creates tickets'];
        yield 'report' => [StartAt::Report, 'Write the report', 'An agent writes a summary'];
    }

    #[DataProvider('laterSteps')]
    public function testAProjectCanStartAtALaterStep(StartAt $startAt, string $button, string $sentence): void
    {
        $stopAt = $startAt->stops()[0];
        $token = $this->button->bar(1)->token;
        self::assertTrue($this->button->press(1, $token, $stopAt, GoAction::Go, $startAt, [new Epic(10, 'Cart', [], true)]), 'It needs no plan.');
        self::assertFalse($this->button->press(1, $token, $stopAt, GoAction::Go, $startAt), 'A second click does nothing.');
        self::assertSame($startAt, $this->projects->startAt(1));
        self::assertSame(StartAt::Tickets === $startAt ? [10 => 'Cart'] : [], $this->projects->plannedEpics(1));
        self::assertStringContainsString($sentence, $this->button->bar(1)->choice($stopAt)->sentence);
        $this->store->pause(1);
        $notes = new NoteStore($this->database);
        self::assertSame([$startAt->ticket()], array_column($notes->all(1), 'title'));

        $says = function () use ($button, $sentence, $stopAt): void {
            $bar = $this->button->bar(1);
            self::assertSame([], $bar->starts, 'It has started.');
            self::assertSame($button, $bar->choice($stopAt)->button);
            self::assertStringContainsString($sentence, $bar->choice($stopAt)->sentence);
        };
        $says();
        $notes->remove((int) $notes->all(1)[0]['id']);
        $this->projects->addTicket(1, 1, $startAt->ticket(), null, true);
        $says();
        $this->database->run("UPDATE ticket SET state = 'done'");
        $says();

        self::assertTrue($this->button->press(1, $this->button->bar(1)->token, $stopAt, GoAction::Go, StartAt::Docs));
        self::assertSame($startAt, $this->projects->startAt(1), 'It only counts the first time.');
    }

    public function testItDoesNotStartWithoutSomethingToWorkOn(): void
    {
        $token = $this->button->bar(1)->token;
        self::assertFalse($this->button->press(1, $token, StopAt::NextEpicTicketed, GoAction::Go, StartAt::Tickets));
        self::assertFalse($this->button->press(1, $token, StopAt::Pr, GoAction::Go, StartAt::Build));
        self::assertFalse($this->store->get(1)->going);
        self::assertSame([], new NoteStore($this->database)->all(1));
    }

    public function testNotesOnAPullRequestGoBackToItsTicket(): void
    {
        $this->tickets('10/1/ready_for_you 10/2/waiting');
        $reviews = new ReviewStore($this->database, new MockClock());
        self::assertFalse($this->button->sendBack(1, $this->button->bar(1)->token, 'Use blue.'), 'Nothing is under review.');
        $id = (int) $this->projects->findTicket(1, 1);
        $reviews->save(1, StopAt::Pr, str_repeat('a', 40), ticketId: $id);
        $token = $this->button->bar(1)->token;
        self::assertFalse($this->button->sendBack(1, $token, "  \n"));
        self::assertFalse($this->button->sendBack(1, 'old', 'Use blue.'));
        self::assertFalse($this->button->press(1, $token, StopAt::Pr, GoAction::Back));

        self::assertTrue($this->button->sendBack(1, $token, ' Use blue. '));
        self::assertFalse($this->button->sendBack(1, $token, 'Use blue.'), 'A second click does nothing.');

        self::assertSame('fixing_review waiting', $this->states());
        self::assertSame('Use blue.', new TicketStore($this->database, new MockClock())->get($id)->note);
        self::assertSame([true, StopAt::Pr, $id], [$this->store->get(1)->going, $this->store->get(1)->stopAt, $this->store->get(1)->ticket]);

        $this->button->press(1, $this->button->bar(1)->token, StopAt::Epic, GoAction::Change);
        self::assertNull($this->store->get(1)->ticket);
    }

    public function testNotesOnAnEpicBecomeTicketsBeforeTheNextEpicStarts(): void
    {
        $this->tickets('10/1/done 20/2/waiting');
        new ReviewStore($this->database, new MockClock())->save(1, StopAt::Epic, str_repeat('a', 40), epic: 10);
        self::assertTrue($this->button->sendBack(1, $this->button->bar(1)->token, "On the cart page:\n- Use blue.\n- Use a bigger font.\n  Only on phones."));

        $notes = new NoteStore($this->database)->all(1);
        self::assertSame(['Use blue.', 'Use a bigger font.'], array_column($notes, 'title'));
        self::assertSame([10, 10], array_column($notes, 'epic_number'));
        self::assertSame("On the cart page:\n\nUse a bigger font.\n  Only on phones.\n\nThis came out of the review at commit ".str_repeat('a', 40).'.', $notes[1]['body']);
        self::assertSame([true, StopAt::Epic, 10], [$this->store->get(1)->going, $this->store->get(1)->stopAt, $this->store->get(1)->epic]);

        // If it stops before they are made, Go makes them.
        $this->store->pause(1);
        $bar = $this->button->bar(1);
        self::assertSame('Make 2 tickets from your notes', $bar->choice(StopAt::Epic)->button);
        self::assertStringContainsString('every PR in epic 1 is merged', $bar->choice(StopAt::Epic)->sentence);
        self::assertTrue($this->button->press(1, $bar->token, StopAt::Epic, GoAction::Go));
        self::assertSame(10, $this->store->get(1)->epic);
    }

    public function testNotesOnAFinishedProject(): void
    {
        $this->tickets('10/1/done');
        new ReviewStore($this->database, new MockClock())->save(1, StopAt::Project, str_repeat('a', 40));
        self::assertTrue($this->button->sendBack(1, $this->button->bar(1)->token, 'Use blue.'));
        $this->store->pause(1);
        self::assertTrue($this->button->bar(1)->isOn);
        self::assertSame('Make the ticket from your notes', $this->button->bar(1)->choice(StopAt::Project)->button);
    }

    public function testAStuckTicketTurnsGoOff(): void
    {
        $this->tickets('10/1/stuck 10/2/testing 10/3/waiting');
        $bar = $this->button->bar(1);
        self::assertFalse($bar->isOn);
        self::assertSame('Decide on 1 ticket first', $bar->choice(StopAt::Epic)->button);
        self::assertFalse($this->button->press(1, $bar->token, StopAt::Epic, GoAction::Go));

        $this->database->run("UPDATE ticket SET state = 'skipped', stuck_reason = NULL, stuck_in = NULL WHERE number = 1");
        self::assertSame('Carry on with #2', $this->button->bar(1)->choice(StopAt::Epic)->button);
    }

    private function tickets(string $tickets): void
    {
        foreach (explode(' ', $tickets) as $ticket) {
            [$epic, $number, $state, $blocker] = [...explode('/', $ticket), null];
            $this->projects->addTicket(1, (int) $number, 'Ticket '.$number, '0' === $epic ? null : (int) $epic);
            $this->database->run('UPDATE ticket SET state = :state, pr_number = 100 + number, blocked_by = :blocked WHERE number = :number', [
                'state' => $state, 'number' => (int) $number, 'blocked' => null === $blocker ? '[]' : '["#'.$blocker.'"]',
            ]);
            if ('stuck' === $state) {
                $this->database->run("UPDATE ticket SET stuck_reason = 'no_tests', stuck_in = 'testing' WHERE number = :number", ['number' => (int) $number]);
            }
        }
    }

    private function states(): string
    {
        return implode(' ', array_column($this->database->select('SELECT state FROM ticket ORDER BY number'), 'state'));
    }
}
