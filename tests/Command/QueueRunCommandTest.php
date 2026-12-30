<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Go\StartAt;
use App\Go\Stop;
use App\Go\StopAt;
use App\Project\Reorder;
use App\Runner\AgentStep;
use App\Runner\Happening;
use App\Runner\StepSetting;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\GoStore;
use App\Storage\JobStore;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;
use App\Storage\ReviewStore;
use App\Storage\StepSettingStore;
use App\Storage\TicketStore;
use App\T3\AgentChoice;
use App\Ticket\TicketEvent;
use App\Ticket\TicketProgress;
use App\Ticket\TicketState;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class QueueRunCommandTest extends KernelTestCase
{
    private string $folder;
    private Database $database;
    private ProjectStore $projects;
    private TicketStore $tickets;
    private int $project;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $_ENV['TICKET_RUNNER_DATA'] = $_SERVER['TICKET_RUNNER_DATA'] = $this->folder.'/data';
        $_ENV['T3_COMMAND'] = $_SERVER['T3_COMMAND'] = __DIR__.'/../Fake/t3';
        $_ENV['GH_COMMAND'] = $_SERVER['GH_COMMAND'] = __DIR__.'/../Fake/gh';
        $_ENV['FAKE_T3'] = $this->folder.'/t3';
        $_ENV['FAKE_GH'] = $this->folder.'/gh';
        $_ENV['FAKE_GH_ACCOUNTS'] = '{"someone":"token"}';
        $_ENV['FAKE_T3_MODELS'] = '{"codex":{"some-model":["low"]}}';
        $this->fake('t3');
        $this->fake('gh');
        $this->shell('git init -q -b main server && cd server && git config user.email a@example.com && git config user.name A && git commit -q --allow-empty -m one && cd .. && git clone -q server shop');
        $clock = new MockClock('2027-01-01');
        $this->database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        $this->projects = new ProjectStore($this->database, $clock);
        $this->tickets = new TicketStore($this->database, $clock);
        $this->project = $this->projects->add('Shop', 'example/shop', $this->folder.'/shop', 'someone');
        (new StepSettingStore($this->database))->save($this->project, AgentStep::Build, new StepSetting(new AgentChoice('codex', 'some-model', []), 30));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['TICKET_RUNNER_DATA', 'T3_COMMAND', 'GH_COMMAND', 'FAKE_T3', 'FAKE_GH', 'FAKE_GH_ACCOUNTS', 'FAKE_T3_MODELS'] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        (new Filesystem())->remove($this->folder);
    }

    public function testItFinishesWhatWasStartedAndBuildsTheNextTicketOnTopOfIt(): void
    {
        // #5 comes first in the queue, but #7 has been started. #6 is still blocked, so #5 is next.
        $this->ticket(6, epic: 1);
        $this->ticket(5, epic: 2);
        $seven = $this->ticket(7, epic: 3);
        $pr = ['number' => 70, 'state' => 'OPEN', 'url' => 'https://pr', 'mergeable' => 'MERGEABLE', 'isCrossRepository' => false];
        $this->shell('git -C server branch ticket/7');
        $commit = trim($this->shell('git -C server rev-parse ticket/7'));
        $this->database->run("UPDATE ticket SET state = 'merging', pr_number = 70, tested_commit = :commit WHERE id = :id", ['commit' => $commit, 'id' => $seven]);
        $this->fake(
            'gh',
            ['out' => [['headRefOid' => $commit] + $pr]],
            ['run' => \sprintf('git -C %s commit -q --allow-empty -m "Merge #7"', escapeshellarg($this->folder.'/server'))],
            ['out' => ['headRefOid' => $commit, 'state' => 'MERGED'] + $pr],
            self::issue(7, open: false),
            self::issue(6, [5]),
            self::issue(5),
            self::issue(5),
            ['out' => []],
            self::issue(5),
            ['out' => ['defaultBranchRef' => ['name' => 'main']]],
            ['out' => []],
            ['out' => []],
        );
        $this->fake('t3', ['out' => ['threadId' => 'mcp:1', 'status' => 'completed', 'reply' => '', 'error' => null, 'output' => ['pr' => 0, 'summary' => '', 'try' => '', 'undone' => '']]]);

        $said = $this->queue(Command::FAILURE, true);

        self::assertStringContainsString('#5 is stuck: pr missing.', $said);
        self::assertStringContainsString('"issues\/5\/labels","-f","labels[]=needs-human"', str_replace('repos\/example\/shop\/', '', (string) file_get_contents($this->folder.'/gh.calls')));
        self::assertSame([['number' => 5]], $this->database->select('SELECT number FROM ticket WHERE labelled'));
        self::assertSame(['7 done', '5 building', '5 stuck'], array_map(
            static fn (array $row): string => $row['number'].' '.$row['state'],
            $this->database->select('SELECT t.number, h.state FROM history h JOIN ticket t ON t.id = h.ticket_id ORDER BY h.id'),
        ));
        $merged = trim($this->shell('git -C server rev-parse main'));
        self::assertNotSame($commit, $merged);
        self::assertStringContainsString('"--worktree","'.$merged.'"', (string) file_get_contents($this->folder.'/t3.calls'), 'The second ticket starts from the merge of the first.');
    }

    public function testAPullRequestThatIsReadyStopsTheQueue(): void
    {
        $this->ticket(5);
        $this->ticket(6);
        $this->database->run("UPDATE ticket SET state = 'ready_for_you', pr_number = 60 WHERE number = 6");
        self::assertStringContainsString('#6 is ready for you. Look at PR #60, then merge it with: ticket:run 1 6 --merge', $this->queue(Command::SUCCESS));
    }

    public function testItSaysWhatKeepsTheTicketsFromStarting(): void
    {
        foreach ([1 => 'waiting', 2 => 'waiting', 3 => 'waiting', 4 => 'waiting', 5 => 'skipped', 6 => 'waiting', 7 => 'skipped', 8 => 'done'] as $number => $state) {
            $this->ticket($number);
            $this->database->run('UPDATE ticket SET state = :state WHERE number = :number', ['state' => $state, 'number' => $number]);
        }
        $this->fake('gh', self::issue(1, [2]), self::issue(2, [3]), self::issue(3, [1]), self::issue(4, [5, 7, 99, 1]), self::issue(6, open: false));

        $said = $this->queue(Command::FAILURE);

        self::assertStringContainsString('#1 is blocked by #2, which is blocked by #3, which is blocked by #1. That is a circle', $said);
        self::assertStringContainsString('#4 is blocked by #5 (skipped) and #7 (skipped) and #99 (not chosen for this project) and #1.', $said);
        self::assertStringContainsString('#6 was closed on GitHub', $said);
        self::assertStringNotContainsString('#2 is blocked', $said);
    }

    public function testTheOrderDecidesWhatRunsNext(): void
    {
        foreach ([5, 6, 7] as $number) {
            $this->ticket($number);
        }
        new Reorder($this->database, $this->projects, new TicketStore($this->database, new MockClock()))->move($this->project, 7, 5);
        $this->fake('gh', self::issue(7, [9]), self::issue(5), ['exit' => 1, 'err' => 'Enough.']);
        $this->queue(Command::FAILURE);
        preg_match_all('/"issue","view","(\d+)"/', (string) file_get_contents($this->folder.'/gh.calls'), $asked);
        self::assertSame(['7', '5', '5'], $asked[1]);
    }

    public function testABlockerThatWasJustClosedIsAskedAboutAgain(): void
    {
        $this->ticket(5);
        $this->ticket(6);
        $this->database->run("UPDATE ticket SET state = 'done' WHERE number = 5");
        $this->fake('gh', self::issue(6, [5]), self::issue(6, [5]), self::issue(6), self::issue(6, [9]));
        self::assertStringContainsString('Issue #6 is blocked by #9.', $this->queue(Command::FAILURE));
    }

    public function testNoAgentStartsWhileAnotherOneIsStillWorking(): void
    {
        $five = $this->ticket(5);
        $this->ticket(6);
        $this->tickets->advance($this->tickets->get($five), new TicketProgress(TicketState::Skipped), new Happening(TicketEvent::YouSkipped));
        $jobs = new JobStore($this->database, new MockClock());
        $job = $jobs->start($five, 'build', 1, 'Do it.', 'codex', 'some-model', null);
        $jobs->useThread($job, 'mcp:1');
        $jobs->finish($job, 'timed_out', null);
        $thread = static fn (string $status, int $questions = 0): array => ['out' => ['thread' => ['threadId' => 'mcp:1', 'title' => '', 'status' => $status, 'pendingRequestCount' => $questions]]];

        $this->fake('gh', self::issue(6), self::issue(6));
        $this->fake('t3', $thread('running'));
        self::assertStringContainsString('An agent is still working on #5 of example/shop.', $this->queue(Command::FAILURE));
        self::assertSame([['state' => 'waiting']], $this->database->select('SELECT state FROM ticket WHERE number = 6'));

        // With a question open, or without the thread, it gets as far as asking GitHub about the PR.
        foreach ([$thread('running', 1), ['exit' => 1, 'err' => 'Thread mcp:1 is no longer available.']] as $reply) {
            $this->fake('gh', self::issue(6), self::issue(6), ['exit' => 1, 'err' => 'Far enough.']);
            $this->fake('t3', $reply);
            self::assertStringContainsString('Far enough.', $this->queue(Command::FAILURE));
            $this->database->run("UPDATE ticket SET state = 'waiting' WHERE number = 6");
        }
    }

    public function testAStuckTicketStopsTheQueue(): void
    {
        foreach ([5, 6] as $number) {
            $this->ticket($number);
        }
        // T3 fails the build. The label cannot be set, which is no reason to do anything else.
        $this->fake('gh', self::issue(5), self::issue(5), ['out' => []], self::issue(5), ['out' => ['defaultBranchRef' => ['name' => 'main']]], ['exit' => 1, 'err' => 'HTTP 502']);
        $this->fake('t3', ['exit' => 1, 'out' => ['threadId' => 'mcp:5', 'status' => 'failed', 'reply' => null, 'error' => 'Broken.']]);

        $said = $this->queue(Command::FAILURE);

        self::assertStringContainsString('A ticket is stuck, so nothing else starts.', $said);
        self::assertStringContainsString('#5 is stuck: agent failed.', $said);
        self::assertSame([['state' => 'waiting']], $this->database->select('SELECT state FROM ticket WHERE number = 6'));
        $this->fake('gh', ['out' => []]);
        self::assertStringContainsString('#5 is stuck', $this->queue(Command::FAILURE), 'It stays stopped.');
    }

    public function testAStuckTicketAlsoStopsWorkThatHasStarted(): void
    {
        $this->ticket(5);
        $this->ticket(6);
        $this->projects->addEpic($this->project, 30, 'An epic without tickets');
        $this->database->run("UPDATE ticket SET state = 'testing', pr_number = 60 WHERE number = 6");
        $this->database->run("UPDATE ticket SET state = 'stuck', stuck_reason = 'failure_not_ours', stuck_in = 'fixing_tests', labelled = 1 WHERE number = 5");

        // Neither GitHub nor T3 is asked for anything.
        self::assertStringContainsString('#5 is stuck: failure not ours.', $this->queue(Command::FAILURE));
        self::assertSame([['state' => 'testing']], $this->database->select('SELECT state FROM ticket WHERE number = 6'));
        self::assertFileDoesNotExist($this->folder.'/gh.calls');
        self::assertFileDoesNotExist($this->folder.'/t3.calls');
    }

    public function testNothingLeftToDo(): void
    {
        self::assertStringContainsString('No tickets are chosen', $this->queue(Command::FAILURE));
        $this->ticket(5);
        $this->database->run("UPDATE ticket SET state = 'done'");
        $main = ['out' => ['defaultBranchRef' => ['name' => 'main']]];
        $this->fake('gh', $main, $main, $main);
        $this->fake('t3', self::summary('A shop.'), self::reportThread());
        self::assertStringContainsString('Every chosen ticket is done.', $this->queue(Command::SUCCESS));
        self::assertSame('A shop.', $this->stop()?->summary);

        // Nothing has changed since, so nobody writes it again.
        $this->fake('gh', $main);
        $this->queue(Command::SUCCESS);
    }

    public function testTheReportIsThereWithoutItsSummary(): void
    {
        $five = $this->ticket(5, 10);
        $this->ticket(6, 10);
        $this->database->run("UPDATE ticket SET state = CASE number WHEN 5 THEN 'done' ELSE 'skipped' END");
        $jobs = new JobStore($this->database, new MockClock());
        $jobs->finish($jobs->start($five, 'build', 1, '', 'codex', 'some-model', null, thread: 'mcp:9'), 'completed', ['summary' => 'Added the cart.', 'undone' => 'No tax.']);
        $main = ['out' => ['defaultBranchRef' => ['name' => 'main']]];
        $go = new GoStore($this->database);
        $this->fake('gh', $main, $main, $main);
        $this->fake('t3', self::reportThread(), self::summary(''));
        $go->go($this->project, StopAt::Epic, 10);
        $this->work();
        $stop = $this->stop();
        self::assertSame([StopAt::Project, null, true], [$stop?->kind, $stop?->summary, $stop?->isNow($go->get($this->project))]);
        self::assertStringContainsString('The agent did not return a summary.', (string) $stop?->summaryProblem);
        self::assertSame([], $go->get($this->project)->problems, 'The project is complete all the same.');

        // You press Go again, and this time you pause while it is written.
        $pause = \sprintf('php -r %s', escapeshellarg(\sprintf('(new PDO("sqlite:%s"))->exec("UPDATE project SET going = 0, go_change = go_change + 1");', $this->folder.'/data/ticket-runner.sqlite')));
        $this->fake('gh', $main, $main, $main);
        $this->fake('t3', self::reportThread(), ['run' => $pause] + self::summary('A shop.'), self::reportThread(), self::reportThread());
        $go->go($this->project, StopAt::Epic, 10);
        $this->work();
        $stop = $this->stop();
        self::assertSame(['A shop.', null, true], [$stop?->summary, $stop?->summaryProblem, $stop?->isNow($go->get($this->project))]);
        $calls = (string) file_get_contents($this->folder.'/t3.calls');
        self::assertStringContainsString('- #5 Ticket 5 (done): Added the cart. Not done: No tax.', $calls);
        self::assertStringContainsString('- #6 Ticket 6 (skipped)', $calls);
        self::assertStringContainsString('--branch","report\/5-2"', $calls);
    }

    /**
     * @return array<string, mixed>
     */
    private static function summary(string $text): array
    {
        return ['out' => ['threadId' => 'mcp:9', 'status' => 'completed', 'reply' => '', 'error' => null, 'output' => ['summary' => $text]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function reportThread(): array
    {
        return ['out' => ['thread' => ['threadId' => 'mcp:9', 'title' => '', 'status' => 'completed', 'branch' => 'report/5-1', 'worktreePath' => null]]];
    }

    public function testTheRunnerStopsAtTheEndOfTheEpic(): void
    {
        foreach ([1 => 10, 2 => 10, 3 => 20] as $number => $epic) {
            $this->ticket($number, $epic);
        }
        $this->database->run("UPDATE ticket SET state = 'done' WHERE number < 3");
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Epic, 10);
        $this->fake('gh', ['out' => ['defaultBranchRef' => ['name' => 'main']]]);
        $this->work();
        $stop = $this->stop();
        self::assertSame([StopAt::Epic, 10, null, trim($this->shell('git -C server rev-parse main')), true], [$stop?->kind, $stop?->epic, $stop?->ticketId, $stop?->commit, $stop?->isNow($go->get($this->project))]);
        self::assertFalse($go->get($this->project)->going);
        self::assertSame([], $go->get($this->project)->problems);
        self::assertSame([['state' => 'waiting']], $this->database->select('SELECT state FROM ticket WHERE number = 3'));

        // A ticket in the epic that waits for one outside it is a reason to stop, and not to start the next epic.
        $this->database->run("UPDATE ticket SET state = 'waiting' WHERE number = 2");
        $this->fake('gh', self::issue(2, [3]));
        $go->go($this->project, StopAt::Epic, 10);
        $this->work();
        self::assertSame(['#2 is blocked by #3.'], $go->get($this->project)->problems);
        self::assertEquals($stop, $this->stop(), 'It did not get where you wanted it to stop.');
        self::assertFalse($stop?->isNow($go->get($this->project)));

        // The last epic is the end of the project.
        $this->database->run("UPDATE ticket SET state = 'done'");
        $go->go($this->project, StopAt::Epic, 20);
        $this->fake('gh', ['out' => ['defaultBranchRef' => ['name' => 'main']]]);
        $this->work();
        self::assertSame(StopAt::Project, $this->stop()?->kind);
    }

    public function testAnEpicIsClosedOnceYouHaveGonePastItsReview(): void
    {
        foreach ([1 => 10, 2 => 20, 3 => 30] as $number => $epic) {
            $this->ticket($number, $epic);
            $this->projects->addEpic($this->project, $epic, 'Epic '.$epic);
        }
        $this->database->run("UPDATE ticket SET state = 'done' WHERE number = 1");
        $main = ['out' => ['defaultBranchRef' => ['name' => 'main']]];
        $go = new GoStore($this->database);
        $closed = fn (): array => array_column($this->database->select('SELECT number FROM epic WHERE closed ORDER BY number'), 'number');

        // The review of epic 10 comes first. Notes on it would become tickets of it.
        $go->go($this->project, StopAt::Epic, 10);
        $this->fake('gh', $main);
        $this->work();
        self::assertSame([], $closed());

        // You go on to epic 20. GitHub closes epic 10, but the app is stopped before it hears that.
        $go->go($this->project, StopAt::Epic, 20);
        $this->fake('gh', self::epic(true, [1 => false]), ['exit' => 1, 'err' => 'The line went dead.'], self::issue(2, [9]));
        $this->work();
        self::assertSame(['#2 is blocked by #9 (not chosen for this project).'], $go->get($this->project)->problems, 'It carries on without it.');
        self::assertSame([], $closed());
        $go->go($this->project, StopAt::Epic, 20);
        $this->fake('gh', self::epic(false, [1 => false]), self::issue(2, [9]));
        $this->work();
        self::assertSame([10], $closed());

        // #2 is skipped, so its issue is open, and so is one that the app does not know. GitHub may also not list them all.
        $this->database->run("UPDATE ticket SET state = 'skipped' WHERE number = 2");
        foreach ([self::epic(true, [2 => true]), self::epic(true, [2 => false, 99 => true]), self::epic(true, [2 => false], 101)] as $epic) {
            $go->go($this->project, StopAt::Epic, 30);
            $this->fake('gh', $epic, self::issue(3, [9]));
            $this->work();
            self::assertSame([10], $closed());
        }

        // At the end there is no review of an epic any more. This is the last chance, so an outage is waited out.
        $this->database->run("UPDATE ticket SET state = 'done'");
        $this->fake('gh', self::epic(true, [2 => false]), ['out' => ''], $main, $main, $main, ['exit' => 1, 'err' => 'HTTP 502'], $main, self::epic(true, [3 => false]), ['out' => '']);
        $this->fake('t3', self::summary('A shop.'), self::reportThread());
        $go->go($this->project, StopAt::Epic, 30);
        $this->work();
        self::assertSame([], $go->get($this->project)->problems);
        self::assertSame([10, 20, 30], $closed());
        self::assertSame('A shop.', $this->stop()?->summary);
        preg_match_all('/"issue","close","(\d+)"/', (string) file_get_contents($this->folder.'/gh.calls'), $asked);
        self::assertSame(['10', '20', '30'], $asked[1]);

        // A new ticket in an epic that you opened again.
        $this->ticket(4, 10);
        self::assertSame([20, 30], $closed());
    }

    /**
     * The step that is finished after you press Pause can be the one that gets it ready.
     */
    public function testAPullRequestIsReadyForReviewEvenIfYouPressedPause(): void
    {
        $id = $this->ticket(5);
        $this->shell('git -C server branch ticket/5');
        $commit = trim($this->shell('git -C server rev-parse ticket/5'));
        $this->database->run("UPDATE ticket SET state = 'testing', reviewed = 1, pr_number = 50 WHERE number = 5");
        $pause = \sprintf('php -r %s', escapeshellarg(\sprintf('(new PDO("sqlite:%s"))->exec("UPDATE project SET going = 0, go_change = go_change + 1");', $this->folder.'/data/ticket-runner.sqlite')));
        $this->fake(
            'gh',
            ['run' => $pause, 'out' => [['number' => 50, 'state' => 'OPEN', 'headRefOid' => $commit, 'url' => 'https://pr', 'mergeable' => 'MERGEABLE', 'isCrossRepository' => false]]],
            ['out' => [['check_runs' => [['id' => 1, 'name' => 'test', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => 'https://run']]]]],
            ['out' => [['statuses' => []]]],
        );
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Pr, null);
        $this->work();
        $stop = $this->stop();
        self::assertSame([StopAt::Pr, $id, $commit, true], [$stop?->kind, $stop?->ticketId, $stop?->commit, $stop?->isNow($go->get($this->project))]);
    }

    public function testNotesBecomeTicketsOnce(): void
    {
        $this->ticket(1, 10);
        $this->ticket(2, 20);
        $this->database->run("UPDATE ticket SET state = 'done' WHERE number = 1");
        $notes = new NoteStore($this->database);
        $notes->add($this->project, 10, 'Use blue.', 'Use blue, please.');
        $notes->add($this->project, 10, 'Use a bigger font.', 'Use a bigger font.');
        $mark = $notes->all($this->project)[0]['mark'];
        // The app was stopped after it made the first issue, and before it had a parent.
        $this->fake(
            'gh',
            ['out' => [['number' => 30, 'body' => 'Use blue. <!-- ticket-runner: '.$mark.' -->']]],
            self::issue(30),
            ['out' => ''],
            ['out' => [['number' => 30, 'body' => 'Use blue. <!-- ticket-runner: '.$mark.' -->']]],
            ['out' => "https://github.com/example/shop/issues/31\n"],
            self::issue(30, [9]),
            self::issue(31, [9]),
        );
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Epic, 10);
        $this->work();

        self::assertSame([], $notes->all($this->project));
        self::assertSame([[30, 10], [31, 10]], array_map(array_values(...), $this->database->select('SELECT number, epic_number FROM ticket WHERE number > 2 ORDER BY position')));
        $calls = (string) file_get_contents($this->folder.'/gh.calls');
        self::assertStringContainsString('"issue","edit","30","--repo","example\/shop","--parent","10"', $calls);
        self::assertStringContainsString('"--title","Use a bigger font.","--body-file","-","--parent","10"', $calls);
        self::assertSame(['#30 is blocked by #9 (not chosen for this project).', '#31 is blocked by #9 (not chosen for this project).'], $go->get($this->project)->problems, 'It did not go on to the next epic.');
    }

    public function testTheDocsBecomeATicket(): void
    {
        $this->projects->savePlan($this->project, 'A shop.');
        $notes = new NoteStore($this->database);
        $notes->add($this->project, 0, 'Write the docs', 'From the plan.', NoteStore::DOCS);
        $this->fake('gh', ['out' => [[]]], ['out' => "https://github.com/example/shop/issues/1\n"], self::issue(1), self::issue(1), ['out' => []], $empty = ['out' => ['defaultBranchRef' => ['name' => '']]], $empty);
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Pr, null);
        $this->work();
        self::assertSame([['number' => 1, 'kind' => 'docs']], $this->database->select('SELECT number, kind FROM ticket'));
        self::assertSame([], $notes->all($this->project));
        self::assertSame(['example/shop has no commits yet, so there is nothing to branch from. Push one first, for example with a README.'], $go->get($this->project)->problems);
    }

    public function testEpicsAreMadeFromTheDocsOnce(): void
    {
        $docs = $this->projects->addTicket($this->project, 1, 'Write the docs', null, true);
        $this->database->run("UPDATE ticket SET state = 'done'");
        $main = ['out' => ['defaultBranchRef' => ['name' => 'main']]];
        $go = new GoStore($this->database);
        $notes = new NoteStore($this->database);

        // An answer that is no use stops the project, and the next Go asks a new agent.
        $this->fake('gh', $main, $main);
        $this->fake('t3', ['out' => ['threadId' => 'mcp:1', 'status' => 'completed', 'reply' => '', 'error' => null, 'output' => ['epics' => []]]]);
        $go->go($this->project, StopAt::Project, null);
        $this->work();
        self::assertSame(['The epics are not made. The agent found nothing to build in the docs. Go tries it again with a new agent. You can change its prompt on the Setup page.'], $go->get($this->project)->problems);

        $epics = [['title' => 'Catalog', 'body' => 'What there is.'], ['title' => 'Cart', 'body' => 'What you want.']];
        $this->fake('gh', $main, $main, ['out' => []], ['out' => "https://github.com/example/shop/issues/10\n"], ['exit' => 1, 'err' => 'Not allowed.'], ...array_fill(0, 9, ['exit' => 1, 'err' => 'Not allowed.']));
        $this->fake(
            't3',
            ['out' => ['thread' => ['threadId' => 'mcp:1', 'title' => '', 'status' => 'completed', 'branch' => 'epics/1-1', 'worktreePath' => null]]],
            ['out' => ['threadId' => 'mcp:2', 'status' => 'completed', 'reply' => '', 'error' => null, 'output' => ['epics' => $epics]]],
            ['out' => ['thread' => ['threadId' => 'mcp:1', 'title' => '', 'status' => 'completed', 'branch' => 'epics/1-1', 'worktreePath' => null]]],
            ['out' => ['thread' => ['threadId' => 'mcp:2', 'title' => '', 'status' => 'completed', 'branch' => 'epics/1-2', 'worktreePath' => null]]],
        );
        $go->go($this->project, StopAt::Project, null);
        $this->work();
        self::assertSame(['Not allowed.'], $go->get($this->project)->problems);
        self::assertSame([], $this->projects->plannedEpics($this->project), 'An epic without its label is not ready.');
        self::assertSame(['Catalog', 'Cart'], array_column($notes->all($this->project), 'title'));
        self::assertStringContainsString('--branch","epics\/1-2"', (string) file_get_contents($this->folder.'/t3.calls'));

        // The first issue is there already, without its label. No agent is asked for the epics again.
        $mark = $notes->all($this->project)[0]['mark'];
        $there = ['out' => [['number' => 10, 'body' => 'What there is. <!-- ticket-runner: '.$mark.' -->']]];
        $this->fake('gh', $there, ['out' => []], $there, ['out' => "https://github.com/example/shop/issues/11\n"], ['out' => []]);
        $go->go($this->project, StopAt::EpicsCreated, null);
        $this->work();
        self::assertSame([], $go->get($this->project)->problems);
        self::assertFalse($go->get($this->project)->going);
        self::assertSame(10, $this->projects->epicWithoutTickets($this->project));
        self::assertSame([['number' => 10, 'title' => 'Catalog'], ['number' => 11, 'title' => 'Cart']], $this->database->select('SELECT number, title FROM epic WHERE planned ORDER BY number'));
        self::assertSame([], $notes->all($this->project));
        self::assertSame(['agent_failed', 'epics_written'], array_column(new TicketStore($this->database, new MockClock())->history($docs), 'event'));
        self::assertStringContainsString('"repos\/example\/shop\/issues\/11\/labels","-f","labels[]=epic"', (string) file_get_contents($this->folder.'/gh.calls'));
    }

    public function testAProjectThatStartsWithItsEpicsWritesNoDocs(): void
    {
        $this->projects->start($this->project, StartAt::Epics);
        $notes = new NoteStore($this->database);
        $notes->add($this->project, 0, 'Create the epics', 'Nothing to build.', NoteStore::DOCS);
        $main = ['out' => ['defaultBranchRef' => ['name' => 'main']]];
        // GitHub is away for a moment after the issue is made.
        $this->fake('gh', ['out' => []], ['out' => "https://github.com/example/shop/issues/1\n"], ['exit' => 1, 'err' => 'HTTP 502'], ['out' => ''], $main, $main);
        $this->fake('t3', ['out' => ['threadId' => 'mcp:1', 'status' => 'completed', 'reply' => '', 'error' => null, 'output' => ['epics' => []]]]);
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Epic, null);
        $this->work();

        self::assertSame(['The epics are not made. The agent found nothing to build in the docs. Go tries it again with a new agent. You can change its prompt on the Setup page.'], $go->get($this->project)->problems);
        self::assertSame(['began_after_docs', 'agent_failed'], array_column($this->tickets->history((int) $this->projects->findTicket($this->project, 1)), 'event'));
        self::assertSame(['epics'], array_column($this->database->select('SELECT step FROM job'), 'step'));
        self::assertSame(2, substr_count((string) file_get_contents($this->folder.'/gh.calls'), '"issue","close","1"'));
    }

    public function testAProjectThatStartsWithTheReportGetsOnlyThat(): void
    {
        $this->projects->start($this->project, StartAt::Report);
        $this->projects->addTicket($this->project, 1, 'Write a report on the project', null, true);
        $main = ['out' => ['defaultBranchRef' => ['name' => 'main']]];
        $this->fake('gh', ['out' => ''], $main, $main, $main);
        $this->fake('t3', self::summary('A shop.'), ['out' => ['thread' => ['threadId' => 'mcp:1', 'title' => '', 'status' => 'completed', 'branch' => 'report/1-1', 'worktreePath' => null]]]);
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Pr, null);
        $this->work();

        self::assertSame([], $go->get($this->project)->problems);
        self::assertSame([StopAt::Project, 'A shop.'], [$this->stop()?->kind, $this->stop()?->summary]);
        self::assertSame(['report'], array_column($this->database->select('SELECT step FROM job'), 'step'));
    }

    public function testAfterTheDocsTheMenuSaysTheEpic(): void
    {
        $this->projects->addTicket($this->project, 1, 'Write the docs', null, true);
        $this->database->run("UPDATE ticket SET state = 'ready_for_you', tested_commit = 'abc', pr_number = 2");
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Pr, null);
        $this->work();
        self::assertSame([StopAt::Epic, false], [$go->get($this->project)->stopAt, $go->get($this->project)->going]);
        self::assertTrue($this->stop()?->isNow($go->get($this->project)));
    }

    public function testEachEpicGetsItsTicketsOnce(): void
    {
        $docs = $this->projects->addTicket($this->project, 1, 'Write the docs', null, true);
        $this->database->run("UPDATE ticket SET state = 'done'");
        $this->projects->addEpic($this->project, 10, 'Catalog');
        $this->projects->addEpic($this->project, 11, 'Cart');
        $this->projects->addEpic($this->project, 12, 'Checkout');
        $go = new GoStore($this->database);
        $notes = new NoteStore($this->database);
        $main = ['out' => ['defaultBranchRef' => ['name' => 'main']]];
        $answer = static fn (string $thread, array ...$tickets): array => ['out' => ['threadId' => $thread, 'status' => 'completed', 'reply' => '', 'error' => null, 'output' => ['tickets' => $tickets]]];
        $thread = static fn (string $id): array => ['out' => ['thread' => ['threadId' => $id, 'title' => '', 'status' => 'completed', 'branch' => 'tickets/1-1', 'worktreePath' => null]]];
        $list = ['title' => 'List the products', 'body' => 'So you see them.', 'criteria' => ['The page lists them.', ' '], 'after' => [], 'blocked_by' => []];

        // Nothing to do, no criteria, and tickets that wait for each other or for something unknown are no use.
        $useless = [
            'The agent found nothing to do for it. If that is right, close the epic on GitHub.' => [],
            'The agent wrote no acceptance criteria for "List the products".' => [['criteria' => ['']] + $list],
            'The agent said that "List the products" waits for a ticket that does not come before it.' => [['after' => [2]] + $list, ['after' => [1]] + $list],
            'The agent said that "Pay" waits for a ticket that does not come before it.' => [$list, ['title' => 'Pay', 'blocked_by' => [99]] + $list],
        ];
        $try = 0;
        foreach ($useless as $why => $tickets) {
            $this->fake('gh', self::issue(10), $main, $main);
            $this->fake('t3', ...(0 === $try ? [] : [$thread('mcp:'.$try)]), ...[$answer('mcp:'.++$try, ...$tickets)]);
            $go->go($this->project, StopAt::Epic, null);
            $this->work();
            self::assertSame(['Epic #10 has no tickets. '.$why.' Go tries it again with a new agent. You can change its prompt on the Setup page.'], $go->get($this->project)->problems);
            self::assertSame([], $notes->all($this->project));
        }

        // The app stops after it made the first ticket, and before GitHub knew its epic.
        $down = ['exit' => 1, 'err' => 'Not allowed.'];
        $this->fake('gh', self::issue(10), $main, $main, ['out' => []], ...array_fill(0, 10, $down));
        $this->fake('t3', $thread('mcp:4'), $answer('mcp:5', $list, ['title' => 'Search', 'after' => [1], 'blocked_by' => [1]] + $list), ...array_map($thread, ['mcp:1', 'mcp:2', 'mcp:3', 'mcp:4', 'mcp:5']));
        $go->go($this->project, StopAt::Epic, null);
        $this->work();
        self::assertSame(['Not allowed.'], $go->get($this->project)->problems);
        self::assertStringContainsString('with these commands: git', (string) file_get_contents($this->folder.'/t3.calls'));

        $there = ['out' => [['number' => 20, 'body' => 'So you see them. <!-- ticket-runner: '.$notes->all($this->project)[0]['mark'].' -->']]];
        $this->fake('gh', $there, self::issue(20), ['out' => ''], $there, ['out' => "https://github.com/example/shop/issues/21\n"]);
        $go->go($this->project, StopAt::NextEpicTicketed, 10);
        $this->work();
        self::assertSame([[20, 10], [21, 10]], array_map(array_values(...), $this->database->select("SELECT number, epic_number FROM ticket WHERE kind = 'ticket' ORDER BY position")));
        self::assertSame(11, $this->projects->epicWithoutTickets($this->project));
        self::assertFalse($go->get($this->project)->going);
        self::assertSame([], $go->get($this->project)->problems);

        $this->fake('gh', self::issue(11), $main, $main, $there, ['out' => "https://github.com/example/shop/issues/22\n"], self::issue(12, open: false));
        $this->fake('t3', $thread('mcp:5'), $answer('mcp:6', ['title' => 'Fill the cart', 'blocked_by' => [21]] + $list), ...array_map($thread, ['mcp:1', 'mcp:2', 'mcp:3', 'mcp:4', 'mcp:5', 'mcp:6']));
        $go->go($this->project, StopAt::AllEpicsTicketed, null);
        $this->work();

        self::assertSame([[20, 10], [21, 10], [22, 11]], array_map(array_values(...), $this->database->select("SELECT number, epic_number FROM ticket WHERE kind = 'ticket' ORDER BY position")));
        self::assertNull($this->projects->epicWithoutTickets($this->project));
        self::assertSame(['done', 'waiting', 'waiting', 'waiting'], array_column($this->projects->tickets($this->project), 'state'));
        self::assertSame([], $go->get($this->project)->problems);
        self::assertFalse($go->get($this->project)->going);
        $calls = str_replace('\\/', '/', (string) file_get_contents($this->folder.'/gh.calls'));
        self::assertStringContainsString('"issue","edit","20","--repo","example/shop","--parent","10"', $calls);
        self::assertStringContainsString('"--title","Search","--body-file","-","--parent","10","--blocked-by","20,1"', $calls);
        self::assertStringContainsString('"--title","Fill the cart","--body-file","-","--parent","11","--blocked-by","21"', $calls);
        self::assertStringContainsString('## Acceptance criteria\\n\\n- [ ] The page lists them.\\n\\n<!--', $calls);
        self::assertStringContainsString('- #10 Catalog\\n  - #20 List the products\\n  - #21 Search\\n- #11 Cart (no tickets yet)', (string) file_get_contents($this->folder.'/t3.calls'));
        $history = array_column(new TicketStore($this->database, new MockClock())->history($docs), 'event');
        self::assertSame(['tickets_written', 'tickets_written'], \array_slice($history, -2));
    }

    public function testNothingElseStartsAfterNotesOnAPullRequest(): void
    {
        $five = $this->ticket(5);
        $this->ticket(6);
        $this->database->run("UPDATE ticket SET state = 'stuck', stuck_reason = 'agent_failed', stuck_in = 'fixing_review', labelled = 1 WHERE number = 5");
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Pr, null, $five);
        $this->work();
        self::assertSame(['#5 is stuck: agent failed.'], $go->get($this->project)->problems);
        self::assertSame([['state' => 'waiting']], $this->database->select('SELECT state FROM ticket WHERE number = 6'));
    }

    private function stop(): ?Stop
    {
        return new ReviewStore($this->database, new MockClock())->find($this->project);
    }

    public function testPauseLetsTheStepFinishAndStartsNothingAfterIt(): void
    {
        $this->ticket(5);
        $this->database->run("UPDATE ticket SET state = 'building' WHERE number = 5");
        $pr = ['number' => 50, 'state' => 'OPEN', 'headRefOid' => str_repeat('a', 40), 'url' => 'https://pr', 'mergeable' => 'MERGEABLE', 'isCrossRepository' => false];
        $this->shell('git -C server branch ticket/5');
        // You press Pause while the step asks GitHub for the PR.
        $pause = \sprintf('php -r %s', escapeshellarg(\sprintf('(new PDO("sqlite:%s"))->exec("UPDATE project SET going = 0, go_change = go_change + 1");', $this->folder.'/data/ticket-runner.sqlite')));
        $this->fake('gh', ['run' => $pause, 'out' => [$pr]]);
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Project, 0);

        $this->work();

        self::assertSame([['state' => 'testing', 'pr_number' => 50]], $this->database->select('SELECT state, pr_number FROM ticket'));
        self::assertSame([false, false], [$go->get($this->project)->going, $go->get($this->project)->busy]);
    }

    public function testTheRunnerWaitsOutAnOutageAndThenSaysWhatIsWrong(): void
    {
        $this->ticket(5);
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Pr, 0);
        $down = ['exit' => 1, 'err' => 'HTTP 502'];
        $this->fake('gh', $down, $down, self::issue(5, [9]));
        $this->work();
        self::assertSame(['#5 is blocked by #9 (not chosen for this project).'], $go->get($this->project)->problems);

        $go->go($this->project, StopAt::Pr, 0);
        $this->fake('gh', ...array_fill(0, 10, $down));
        $this->work();
        self::assertSame(['HTTP 502'], $go->get($this->project)->problems);
        self::assertFalse($go->get($this->project)->going);
    }

    public function testTheRunnerDoesNotStartWithAModelThatIsGone(): void
    {
        $this->ticket(5);
        $settings = new StepSettingStore($this->database);
        $settings->save($this->project, AgentStep::Review, new StepSetting(new AgentChoice('codex', 'old-model')));
        $go = new GoStore($this->database);
        $go->go($this->project, StopAt::Pr, 0);
        $this->work();
        self::assertSame(['Review the PR: T3 Code does not offer the model "old-model" for Codex. Choose again on the Setup page.'], $go->get($this->project)->problems);
        self::assertFalse($go->get($this->project)->going);
        self::assertSame(['review'], array_keys($settings->problems($this->project)));
        self::assertSame([['state' => 'waiting']], $this->database->select('SELECT state FROM ticket'));
    }

    private function work(): void
    {
        self::ensureKernelShutdown();
        $command = new CommandTester((new Application(self::bootKernel()))->find('work'));
        self::assertSame(Command::SUCCESS, $command->execute(['--once' => true]), $command->getDisplay());
    }

    private function ticket(int $number, ?int $epic = null): int
    {
        return $this->projects->addTicket($this->project, $number, 'Ticket '.$number, $epic);
    }

    /**
     * @param list<int> $blockers
     *
     * @return array<string, mixed>
     */
    private static function issue(int $number, array $blockers = [], bool $open = true): array
    {
        return ['out' => [
            'number' => $number, 'title' => 'Ticket '.$number, 'body' => '', 'state' => $open ? 'OPEN' : 'CLOSED', 'labels' => [], 'parent' => null,
            'blockedBy' => ['totalCount' => \count($blockers), 'nodes' => array_map(static fn (int $blocker): array => ['number' => $blocker, 'state' => 'OPEN', 'url' => 'https://github.com/example/shop/issues/'.$blocker], $blockers)],
        ]];
    }

    /**
     * @param array<int, bool> $issues whether each one is open
     *
     * @return array<string, mixed>
     */
    private static function epic(bool $open, array $issues, ?int $total = null): array
    {
        return ['out' => ['state' => $open ? 'OPEN' : 'CLOSED', 'subIssues' => [
            'totalCount' => $total ?? \count($issues),
            'nodes' => array_map(static fn (int $number, bool $isOpen): array => ['number' => $number, 'state' => $isOpen ? 'OPEN' : 'CLOSED'], array_keys($issues), $issues),
        ]]];
    }

    /**
     * Returns what the command printed, on one line.
     */
    private function queue(int $expected, bool $merge = false): string
    {
        self::ensureKernelShutdown();
        $command = new CommandTester((new Application(self::bootKernel()))->find('queue:run'));
        $code = $command->execute(['project' => $this->project, '--merge' => $merge]);
        $said = (string) preg_replace('/\s+/', ' ', $command->getDisplay());
        self::assertSame($expected, $code, $said);

        return $said;
    }

    /**
     * @param array<string, mixed> ...$replies
     */
    private function fake(string $command, array ...$replies): void
    {
        file_put_contents($this->folder.'/'.$command, json_encode($replies, \JSON_THROW_ON_ERROR));
    }

    private function shell(string $command): string
    {
        return Process::fromShellCommandline($command, $this->folder)->mustRun()->getOutput();
    }
}
