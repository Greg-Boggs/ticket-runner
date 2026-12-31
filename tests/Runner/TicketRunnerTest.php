<?php

declare(strict_types=1);

namespace App\Tests\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\Go\FixedOrders;
use App\Go\StopAt;
use App\Prompt\PromptWriter;
use App\Runner\AgentPaused;
use App\Runner\AgentStep;
use App\Runner\AgentWork;
use App\Runner\BuildStep;
use App\Runner\CannotContinue;
use App\Runner\FailedLogs;
use App\Runner\Finding;
use App\Runner\FixConflictStep;
use App\Runner\FixReviewStep;
use App\Runner\FixTestsStep;
use App\Runner\Happening;
use App\Runner\MergeStep;
use App\Runner\PullRequests;
use App\Runner\ReviewStep;
use App\Runner\RunnerLock;
use App\Runner\StepSetting;
use App\Runner\TestStep;
use App\Runner\Ticket;
use App\Runner\TicketRunner;
use App\Runner\Worktrees;
use App\Setup\Computer;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\FindingStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\Storage\TicketStore;
use App\T3\AgentChoice;
use App\T3\T3;
use App\Ticket\StuckReason;
use App\Ticket\TicketEvent;
use App\Ticket\TicketMachine;
use App\Ticket\TicketProgress;
use App\Ticket\TicketRules;
use App\Ticket\TicketState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class TicketRunnerTest extends TestCase
{
    private string $folder;
    private string $latest;
    private Database $database;
    private MockClock $clock;
    private int $project;
    private int $ticket;
    private EventDispatcher $events;
    /** @var list<AgentPaused> */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/ticket-runner-test-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $_ENV['FAKE_GH'] = $this->folder.'/gh';
        $_ENV['FAKE_T3'] = $this->folder.'/t3';
        $_ENV['FAKE_GH_ACCOUNTS'] = '{"someone":"token"}';
        $this->t3();

        // The project's folder is one commit behind the server, as it often will be.
        $this->shell('git init -q -b main server && cd server && git config user.email a@example.com && git config user.name A && git commit -q --allow-empty -m one');
        $this->shell('git clone -q server shop && cd server && git commit -q --allow-empty -m two');
        $this->latest = trim($this->shell('git -C server rev-parse main'));
        $this->shell('cd server && git checkout -q -b ticket/289 && git commit -q --allow-empty -m built');

        $this->clock = new MockClock('2027-01-01');
        $this->database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        $this->addProject();
        $this->events = new EventDispatcher();
        $this->events->addListener(AgentPaused::class, function (AgentPaused $pause): void {
            $this->pauses[] = $pause;
        });
    }

    protected function tearDown(): void
    {
        unset($_ENV['FAKE_GH'], $_ENV['FAKE_T3'], $_ENV['FAKE_GH_ACCOUNTS']);
        (new Filesystem())->remove($this->folder);
    }

    public function testATicketIsBuiltAndTested(): void
    {
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch(), self::prs(self::pr()), self::prs(self::pr()), ...self::checks('in_progress'), ...[self::prs(self::pr())], ...self::checks('success'));
        $this->t3(self::built(['pr' => 351, 'summary' => 'Did it.', 'try' => '', 'undone' => '']));

        $states = [];
        $ticket = $this->work($states);

        self::assertSame(['building', 'testing', 'reviewing'], $states);
        self::assertSame(351, $ticket->prNumber);
        self::assertSame('mcp:1', $ticket->buildThread);
        self::assertSame($this->head(), $ticket->testedCommit);

        $call = $this->calls('t3')[0];
        self::assertIsArray($call['arguments']);
        $arguments = implode(' ', array_filter($call['arguments'], is_string(...)));
        self::assertStringContainsString('--branch ticket/289 ', $arguments);
        self::assertStringContainsString('--worktree '.$this->latest.' ', $arguments, 'The agent starts from the newest commit on the server.');
        self::assertStringContainsString('--provider codex --model some-model --option reasoningEffort=high', $arguments);
        self::assertIsString($call['input']);
        self::assertStringContainsString('Payments fail sometimes.', $call['input']);

        $job = (new JobStore($this->database, $this->clock))->forTicket($this->ticket)[0];
        self::assertSame(['build', 'completed', 'mcp:1', 'high', $call['input']], [$job['step'], $job['outcome'], $job['thread'], $job['effort'], $job['prompt']]);
        self::assertSame(
            ['started', 'pr_opened', 'tests_passed'],
            array_column($this->database->select('SELECT event FROM history ORDER BY id'), 'event'),
        );
    }

    public function testAPullRequestThatDoesNotExistIsNotBelieved(): void
    {
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch(), self::prs());
        $this->t3(self::built(['pr' => 351, 'summary' => 'Did it.', 'try' => '', 'undone' => '']));

        $ticket = $this->work();

        self::assertSame(StuckReason::PrMissing, $ticket->progress->stuckReason);
        self::assertStringContainsString('no open PR', $this->lastDetail());
    }

    public function testAMissingResultDoesNotMatterWhenThePullRequestExists(): void
    {
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch(), self::prs(self::pr()), self::prs(self::pr()), ...self::checks('success'));
        $this->t3(self::built(null));

        self::assertSame(TicketState::Reviewing, $this->work()->progress->state);
    }

    public function testARetriedBuildCarriesOnInItsOwnThreadWithTheNote(): void
    {
        // T3 never said which thread it was, because the app stopped waiting. The PR is there, but the note asks for more.
        $job = $this->stuck(TicketState::Building, 'timed_out', null, 'Use the "blue" one.');
        $title = \sprintf('#289 Retry failed payments (build, job %d)', $job);
        $found = ['out' => ['thread' => ['threadId' => 'mcp:7', 'title' => $title, 'status' => 'completed', 'branch' => 'ticket/289', 'runCount' => 1]]];
        $this->gh(self::prs(self::pr()), self::prs(self::pr()));
        $this->t3(['out' => [['threadId' => 'mcp:7', 'title' => $title]]], $found, ['out' => ['ok' => true]], self::built(['pr' => 351, 'summary' => '', 'try' => '', 'undone' => ''], 'mcp:7'));

        $ticket = $this->work(until: TicketState::Testing);

        self::assertSame(['mcp:7', null], [$ticket->buildThread, $ticket->note]);
        $send = $this->calls('t3')[3];
        self::assertIsArray($send['arguments']);
        self::assertSame(['thread', 'send', 'mcp:7'], \array_slice($send['arguments'], 0, 3));
        self::assertIsString($send['input']);
        self::assertStringContainsString('Carry on from what is in your worktree', $send['input']);
        self::assertStringEndsWith('Use the "blue" one.', $send['input']);
        self::assertStringNotContainsString('is now at commit', $send['input'], 'It may have work that it never pushed.');
    }

    public function testARetriedBuildWithoutANoteOnlyLooksForThePullRequest(): void
    {
        $this->stuck(TicketState::Building, 'timed_out', 'mcp:1');
        $this->gh(self::prs(self::pr()));
        self::assertSame(TicketState::Testing, $this->work(until: TicketState::Testing)->progress->state);
    }

    public function testARetryWithoutItsThreadIsStuckAgain(): void
    {
        $this->stuck(TicketState::Building, 'failed', 'mcp:1');
        $this->gh(self::prs());
        $this->t3(['exit' => 1, 'err' => 'Thread mcp:1 is no longer available.']);
        self::assertSame(StuckReason::AgentFailed, $this->work()->progress->stuckReason);
        self::assertStringContainsString('no longer in T3 Code', $this->lastDetail());
    }

    public function testANoteAboutMissingTestsGoesToTheBuilder(): void
    {
        $this->stuck(TicketState::Testing, 'completed', 'mcp:1', 'Add tests.');
        $this->gh(self::prs(self::pr()), self::prs(self::pr()), ...self::checks('success'));
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], $this->pushes(self::built(['summary' => 'Added them.', 'try' => ''])));

        $states = [];
        $this->work($states);

        self::assertSame(['testing', 'reviewing'], $states);
        self::assertIsString($this->calls('t3')[2]['input']);
        self::assertStringEndsWith('Add tests.', $this->calls('t3')[2]['input']);
    }

    public function testANoteForTheReviewer(): void
    {
        $this->reviewing();
        $this->stuck(TicketState::Reviewing, 'completed', 'mcp:1', 'Look at the prices.');
        $this->gh(self::prs(self::pr()), self::issue(), ['out' => [[]]], []);
        $this->t3(self::built(['findings' => []], 'mcp:2'));

        $this->work(until: TicketState::ReadyForYou);

        self::assertIsString($this->calls('t3')[0]['input']);
        self::assertStringEndsWith('Look at the prices.', $this->calls('t3')[0]['input']);
    }

    public function testNoTestsAfterAWhileIsStuck(): void
    {
        $this->database->run("UPDATE ticket SET state = 'testing'");
        $none = [self::prs(self::pr()), ...self::checks()];
        $this->gh(...array_merge(...array_fill(0, 13, $none)));
        $started = $this->clock->now()->getTimestamp();

        self::assertSame(StuckReason::NoTests, $this->work()->progress->stuckReason);
        self::assertSame(120, $this->clock->now()->getTimestamp() - $started);
    }

    public function testNoTestsCanBeAllowed(): void
    {
        $this->database->run("UPDATE ticket SET state = 'testing'");
        $this->database->run('UPDATE project SET allow_no_tests = 1');
        $this->gh(...array_merge(...array_fill(0, 13, [self::prs(self::pr()), ...self::checks()])));

        $ticket = $this->work();
        self::assertSame(TicketState::Reviewing, $ticket->progress->state);
        self::assertSame($this->head(), $ticket->testedCommit);
    }

    public function testTheDocsAreWrittenFromThePlan(): void
    {
        $this->docs('docs/plan.md', 'README.md');
        $this->gh(self::issue(), self::prs(), self::defaultBranch(), self::defaultBranch(), self::prs(self::pr()), self::prs(self::pr()), self::defaultBranch(), ...self::checks(), ...array_merge(...array_fill(0, 12, [self::prs(self::pr()), ...self::checks()])));
        $this->t3(self::built(['pr' => 351, 'summary' => 'Wrote it.', 'try' => '', 'undone' => '']));

        $ticket = $this->work();
        self::assertSame(TicketState::Reviewing, $ticket->progress->state, 'A new project has no tests, and that is fine for its docs.');
        self::assertIsString($prompt = $this->calls('t3')[0]['input']);
        self::assertStringContainsString("# The plan\n\nA shop with [PR] in it.", $prompt);
        self::assertSame(['docs'], array_column($this->database->select('SELECT step FROM job'), 'step'));

        // The one who reviews it needs the plan too.
        (new StepSettingStore($this->database))->save($this->project, AgentStep::Review, new StepSetting(new AgentChoice('claudeAgent', 'reviewer'), 30));
        $this->gh(self::prs(self::pr()), self::issue(), ['out' => [[]]], []);
        $this->t3(self::built(['findings' => []], 'mcp:2'));
        $before = \count($this->calls('t3'));
        self::assertSame(TicketState::ReadyForYou, $this->work(until: TicketState::ReadyForYou)->progress->state);
        self::assertIsString($prompt = $this->calls('t3')[$before]['input']);
        self::assertStringContainsString('A shop with [PR] in it.', $prompt);
    }

    public function testADocsPullRequestThatChangesOtherFilesIsStuck(): void
    {
        $this->docs('README.md', 'src/index.php', 'composer.json');
        $this->testing();
        $this->gh(self::prs(self::pr()), self::defaultBranch());

        self::assertSame(StuckReason::NotOnlyDocs, $this->work()->progress->stuckReason);
        self::assertStringContainsString("it also changes:\ncomposer.json\nsrc/index.php\n", $this->lastDetail());
        self::assertStringNotContainsString('README.md', $this->lastDetail());
    }

    public function testAShortGitHubOutageIsWaitedOut(): void
    {
        $this->database->run("UPDATE ticket SET state = 'testing'");
        $this->gh(['exit' => 1, 'err' => 'HTTP 502'], self::prs(self::pr()), ['exit' => 1, 'err' => 'HTTP 502'], self::prs(self::pr()), ...self::checks('success'));

        self::assertSame(TicketState::Reviewing, $this->work()->progress->state);
    }

    public function testAFailedTestIsFixedInTheBuildingThread(): void
    {
        $this->testing();
        (new StepSettingStore($this->database))->save($this->project, AgentStep::FixTests, new StepSetting(new AgentChoice('claudeAgent', 'fixer'), 30));
        $this->gh(
            self::prs(self::pr()), ...self::checks('failure'),
            ...[self::prs(self::pr())], ...self::checks('failure'),
            ...[['out' => "2027-01-01T00:00:00.123Z It broke here.\n2027-01-01T00:00:01.123Z ##[error]exit 1\n2027-01-01T00:00:02.123Z Cleaning up"]],
            ...[self::prs(self::pr())], ...self::checks('success'),
        );
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], $this->pushes(self::built(['outcome' => 'fixed', 'reason' => 'A typo.'])));
        $before = $this->head();

        $states = [];
        $ticket = $this->work($states);

        self::assertSame(['fixing_tests', 'testing', 'reviewing'], $states);
        self::assertNotSame($before, $this->head());
        self::assertSame($this->head(), $ticket->testedCommit);
        self::assertSame(1, $ticket->progress->testFixes);
        [, $configure, $send] = $this->calls('t3');
        self::assertSame(['thread', 'configure', 'mcp:1', '--provider', 'claudeAgent', '--model', 'fixer', '--json'], $configure['arguments']);
        self::assertIsArray($send['arguments']);
        self::assertSame(['thread', 'send', 'mcp:1'], \array_slice($send['arguments'], 0, 3));
        self::assertIsString($send['input']);
        self::assertStringContainsString("It broke here.\n##[error]exit 1", $send['input']);
        self::assertStringNotContainsString('Cleaning up', $send['input']);
    }

    public function testWorkspaceRefusalStopsTheTestFixAndKeepsTheError(): void
    {
        $this->testing();
        $this->gh(self::prs(self::pr()), ...self::checks('failure'), ...[self::prs(self::pr())], ...self::checks('failure'), ...[['out' => 'log']]);
        $error = "Couldn't recreate the missing workspace of thread mcp:1, so the message was not sent. The recipes/example folder holds a separate checkout.";
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], ['exit' => 1, 'err' => $error]);

        try {
            $this->work();
            self::fail('Expected the queue to stop.');
        } catch (CannotContinue $e) {
            self::assertStringContainsString($error, $e->getMessage());
            self::assertStringNotContainsString('lost contact', $e->getMessage());
        }

        self::assertSame([['outcome' => 'refused']], $this->database->select('SELECT outcome FROM job'));
        self::assertCount(3, $this->calls('t3'));
    }

    public function testThreeFixesThatDoNotHelpLeaveTheTicketStuck(): void
    {
        $this->testing();
        $replies = [];
        for ($i = 0; $i < 3; ++$i) {
            array_push($replies, self::prs(self::pr()), ...self::checks('failure'));
            array_push($replies, self::prs(self::pr()), ...self::checks('failure'));
            $replies[] = ['out' => 'log'];
        }
        $this->gh(...$replies, ...[self::prs(self::pr())], ...self::checks('failure'));
        $fix = [self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], $this->pushes(self::built(['outcome' => 'fixed', 'reason' => 'Now it works.']))];
        $this->t3(...$fix, ...$fix, ...$fix);

        $ticket = $this->work();

        self::assertSame(StuckReason::TestsKeepFailing, $ticket->progress->stuckReason);
        self::assertSame('test https://run', $this->lastDetail());
        self::assertSame([1, 2, 3], array_column((new JobStore($this->database, $this->clock))->forTicket($this->ticket), 'attempt'));
    }

    public function testAFailureThatIsNotOursNeedsAPerson(): void
    {
        $this->testing();
        $same = self::prs(self::pr());
        $this->gh($same, ...self::checks('failure'), ...[$same], ...self::checks('failure'), ...[['out' => 'log']]);
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], self::built(['outcome' => 'not_caused_by_this_pr', 'reason' => 'The registry is down.']));

        self::assertSame(StuckReason::FailureNotOurs, $this->work()->progress->stuckReason);
        self::assertSame('The registry is down.', $this->lastDetail());
    }

    public function testAClaimedFixWithoutACommitCountsAsAnAttempt(): void
    {
        $this->testing();
        $this->database->run('UPDATE ticket SET test_fixes = 2');
        $same = self::prs(self::pr());
        $this->gh($same, ...self::checks('failure'), ...[$same], ...self::checks('failure'), ...[['out' => 'log']]);
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], self::built(['outcome' => 'fixed', 'reason' => 'Done.']));

        self::assertSame(StuckReason::TestsKeepFailing, $this->work()->progress->stuckReason);
        self::assertStringContainsString('without pushing a commit', $this->lastDetail());
    }

    public function testAReviewIsDoneByAnotherAgentAndItsFindingsAreAnswered(): void
    {
        $before = $this->reviewing();
        $this->gh(
            self::prs(self::pr()), self::issue(), ['out' => [[]]], [],
            self::prs(self::pr()), ['out' => [[]]], [],
            self::prs(self::pr()), ...self::checks('success'),
        );
        $this->t3(
            self::built(['findings' => [
                ['severity' => 'high', 'file' => 'src/Pay.php:3', 'problem' => 'It charges twice.'],
                ['severity' => 'low', 'file' => 'src/Pay.php:9', 'problem' => 'Never retries.'],
                ['severity' => 'low', 'file' => 'README.md', 'problem' => 'Out of date.'],
            ]], 'mcp:2'),
            self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]],
            $this->pushes(self::built(['answers' => [['finding' => 1, 'fixed' => true, 'reason' => 'Added a key.'], ['finding' => 2, 'fixed' => false, 'reason' => 'It does, on line 12.']]])),
        );

        $states = [];
        $ticket = $this->work($states, null);

        self::assertSame(['fixing_review', 'testing', 'ready_for_you'], $states);
        self::assertSame('mcp:1', $ticket->buildThread, 'The review does not replace the building thread.');
        self::assertNotSame($before, $this->head());
        self::assertSame($this->head(), $ticket->testedCommit);
        self::assertEquals([
            new Finding(1, 'high', 'src/Pay.php:3', 'It charges twice.', true, 'Added a key.'),
            new Finding(2, 'low', 'src/Pay.php:9', 'Never retries.', false, 'It does, on line 12.'),
            new Finding(3, 'low', 'README.md', 'Out of date.', false, 'The agent did not answer this finding.'),
        ], (new FindingStore($this->database))->forTicket($this->ticket));

        [$review, , , $fix] = $this->calls('t3');
        self::assertIsArray($review['arguments']);
        $arguments = implode(' ', array_filter($review['arguments'], is_string(...)));
        self::assertStringContainsString(' start ', $arguments);
        self::assertStringContainsString('--worktree '.$before.' --branch review/289-1 --provider claudeAgent --model reviewer', $arguments);
        self::assertIsArray($fix['arguments']);
        self::assertSame(['thread', 'send', 'mcp:1'], \array_slice($fix['arguments'], 0, 3));
        self::assertIsString($fix['input']);
        self::assertStringContainsString('1. [high] src/Pay.php:3: It charges twice.', $fix['input']);
        self::assertStringContainsString('is now at commit '.$before, $fix['input']);

        $posts = array_values(array_filter(array_column($this->calls('gh'), 'input'), is_string(...)));
        self::assertCount(2, $posts);
        self::assertStringContainsString('1. **High**, `src/Pay.php:3`: It charges twice.', $posts[0]);
        self::assertStringContainsString('2. **Not fixed.** It does, on line 12.', $posts[1]);
    }

    public function testAnEmptyReviewIsReadyForYou(): void
    {
        $this->reviewing();
        $this->gh(self::prs(self::pr()), self::issue(), ['out' => [[]]], []);
        $this->t3(self::built(['findings' => []], 'mcp:2'));

        $states = [];
        $this->work($states, null);
        self::assertSame(['ready_for_you'], $states);
    }

    public function testAFinishedReviewIsUsedAgainAfterARestart(): void
    {
        $this->reviewing();
        $jobs = new JobStore($this->database, $this->clock);
        $jobs->finish($jobs->start($this->ticket, 'review', 1, 'Review it.', 'a', 'b', null, $this->head()), 'completed', ['findings' => []]);
        $this->gh(self::prs(self::pr()), ['out' => [[['body' => 'x <!-- ticket-runner: review of #289 -->']]]]);

        // The fake t3 fails on any call, so this proves that no second review starts.
        self::assertSame(TicketState::ReadyForYou, $this->work(until: null)->progress->state);
    }

    public function testAnOlderFinishedReviewIsDiscarded(): void
    {
        $this->reviewing();
        $jobs = new JobStore($this->database, $this->clock);
        $jobs->finish($jobs->start($this->ticket, 'review', 1, 'Review it.', 'a', 'b', null, str_repeat('b', 40)), 'completed', ['findings' => []]);
        $this->gh(self::prs(self::pr()));

        $states = [];
        $ticket = $this->work($states, TicketState::Testing);
        self::assertSame(TicketState::Testing, $ticket->progress->state);
        self::assertFalse($ticket->progress->reviewed);
    }

    public function testAReviewThatIsNotAListNeedsAPerson(): void
    {
        $this->reviewing();
        $this->gh(self::prs(self::pr()), self::issue());
        $this->t3(self::built(['findings' => [['severity' => 'high']]], 'mcp:2'));

        self::assertSame(StuckReason::AgentFailed, $this->work(until: null)->progress->stuckReason);
        self::assertStringContainsString('did not return a list of findings', $this->lastDetail());
    }

    public function testOnlyTestedCodeIsReviewed(): void
    {
        $tested = $this->reviewing();
        $this->shell('cd server && git commit -q --allow-empty -m later');
        // GitHub's API still names the old commit here, as it really does just after a push.
        $this->gh(self::prs(self::pr($tested)));

        self::assertSame(TicketState::Testing, $this->work(until: TicketState::Testing)->progress->state);
    }

    public function testClaimedFixesWithoutACommitNeedAPerson(): void
    {
        $this->reviewing();
        $this->database->run("UPDATE ticket SET state = 'fixing_review', reviewed = 1");
        (new FindingStore($this->database))->save($this->ticket, [new Finding(1, 'high', 'a', 'b')]);
        $this->gh(self::prs(self::pr()));
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], self::built(['answers' => [['finding' => 1, 'fixed' => true, 'reason' => 'Done.']]]));

        self::assertSame(StuckReason::AgentFailed, $this->work(until: null)->progress->stuckReason);
        self::assertStringContainsString('pushed nothing', $this->lastDetail());
        self::assertNull((new FindingStore($this->database))->forTicket($this->ticket)[0]->fixed);
    }

    public function testDecliningEveryFindingNeedsNoCommit(): void
    {
        $this->reviewing();
        $this->database->run("UPDATE ticket SET state = 'fixing_review', reviewed = 1");
        (new FindingStore($this->database))->save($this->ticket, [new Finding(1, 'low', 'a', 'b')]);
        $this->gh(self::prs(self::pr()), ['out' => [[]]], [], self::prs(self::pr()), ...self::checks('success'));
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], self::built(['answers' => [['finding' => 1, 'fixed' => false, 'reason' => 'It is right as it is.']]]));

        self::assertSame(TicketState::ReadyForYou, $this->work(until: null)->progress->state);
    }

    public function testYourApprovalMergesClosesAndCleansUp(): void
    {
        $this->ready();
        $clean = $this->worktree('ticket/289', 'mcp:1');
        $dirty = $this->worktree('review/289-1', 'mcp:2');
        file_put_contents($dirty.'/notes.txt', 'not saved anywhere else');
        $this->gh(self::prs(self::pr()), [], self::merged(), self::issue(), []);
        $this->t3(self::thread('mcp:1', 'ticket/289', $clean), self::thread('mcp:2', 'review/289-1', $dirty));

        $states = [];
        $this->work($states, null, true);

        self::assertSame(['merging', 'done'], $states);
        $calls = $this->calls('gh');
        self::assertSame(['pr', 'merge', '351', '--repo', 'example/shop', '--squash', '--match-head-commit', $this->head()], $calls[1]['arguments']);
        self::assertSame(['issue', 'close', '289', '--repo', 'example/shop'], $calls[4]['arguments']);
        self::assertDirectoryDoesNotExist($clean);
        self::assertStringContainsString('ticket/289', $this->shell('git -C shop branch --list ticket/289'), 'The branch stays.');
        self::assertFileExists($dirty.'/notes.txt');
        self::assertStringContainsString('Left the worktree of thread mcp:2', $this->lastDetail());
    }

    public function testNothingMergesWithoutYourApproval(): void
    {
        $this->ready();
        // The fake gh fails on any call.
        self::assertSame(TicketState::ReadyForYou, $this->work()->progress->state);
    }

    public function testAWorktreeThatIsNotTheTicketsOrIsBusyIsLeft(): void
    {
        $this->merging();
        $other = $this->worktree('something-else', 'mcp:1');
        $busy = $this->worktree('review/289-1', 'mcp:2');
        $this->gh(self::merged(true), self::issue(), []);
        $this->t3(self::thread('mcp:1', 'something-else', $other), self::thread('mcp:2', 'review/289-1', $busy, 'running'));

        self::assertSame(TicketState::Done, $this->work()->progress->state);
        self::assertDirectoryExists($other);
        self::assertDirectoryExists($busy);
        self::assertStringContainsString('on the branch "something-else"', $this->lastDetail());
        self::assertStringContainsString('still busy', $this->lastDetail());
    }

    public function testAMergeThatAlreadyHappenedIsFinished(): void
    {
        $this->merging();
        $closed = self::issue();
        self::assertIsArray($closed['out']);
        $closed['out']['state'] = 'CLOSED';
        $this->gh(self::merged(true), $closed);

        self::assertSame(TicketState::Done, $this->work()->progress->state);
    }

    public function testAPushAfterTheTestsBlocksTheMerge(): void
    {
        $this->merging();
        $this->shell('cd server && git commit -q --allow-empty -m later');
        $this->gh(self::prs(self::pr()));

        self::assertSame(TicketState::Testing, $this->work(until: TicketState::Testing)->progress->state);
        self::assertCount(1, $this->calls('gh'), 'It did not try to merge.');
    }

    public function testAConflictIsResolvedAndTestedAgain(): void
    {
        $this->merging();
        $this->gh(
            ...$this->conflict(),
            ...[self::prs(self::pr()), self::defaultBranch(), self::prs(self::pr())],
            ...self::checks('success'),
        );
        $this->t3(self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], $this->pushes(self::built(['reason' => 'Kept both.'])));

        $states = [];
        $ticket = $this->work($states);

        self::assertSame(['fixing_conflict', 'testing', 'ready_for_you'], $states);
        self::assertSame($this->head(), $ticket->testedCommit);
        $send = $this->calls('t3')[2];
        self::assertIsString($send['input']);
        self::assertStringContainsString('merge origin/main into the branch', $send['input']);
    }

    public function testAConflictThatStaysNeedsAPerson(): void
    {
        $this->merging();
        $ask = [self::prs(self::pr()), self::defaultBranch()];
        $this->gh(...$this->conflict(), ...$ask, ...$ask);
        $nothing = [self::thread('mcp:1', 'ticket/289', '/w'), ['out' => ['ok' => true]], self::built(['reason' => 'I cannot tell which is right.'])];
        $this->t3(...$nothing, ...$nothing);

        self::assertSame(StuckReason::ConflictKeepsReturning, $this->work()->progress->stuckReason);
        self::assertStringContainsString('I cannot tell which is right.', $this->lastDetail());
    }

    public function testLongLogsAreShortenedAndSaySo(): void
    {
        $log = str_repeat("é noise\n", 5000)."the reason\n##[error]exit 1\ncleanup";
        $short = FailedLogs::shorten($log, 2000);

        self::assertLessThan(2200, \strlen($short));
        self::assertStringStartsWith('[The first part of this log was left out.', $short);
        self::assertStringEndsWith("the reason\n##[error]exit 1", $short);
        self::assertTrue(mb_check_encoding($short, 'UTF-8'));
        self::assertSame('short', FailedLogs::shorten("short\n", 2000));
    }

    public function testAnEarlierPullRequestIsPickedUpWithoutANewAgent(): void
    {
        $this->database->run("UPDATE ticket SET state = 'building'");
        $this->gh(self::prs(self::pr()), self::prs(self::pr()), ...self::checks('success'));

        self::assertSame(TicketState::Reviewing, $this->work()->progress->state);
        self::assertSame([], (new JobStore($this->database, $this->clock))->forTicket($this->ticket));
    }

    public function testABlockedTicketDoesNotStart(): void
    {
        $this->gh(self::issue([['number' => 12, 'state' => 'OPEN', 'url' => 'https://github.com/example/shop/issues/12']]));

        try {
            $this->work();
            self::fail('Expected an exception.');
        } catch (CannotContinue $e) {
            self::assertSame('Issue #289 is blocked by #12.', $e->getMessage());
        }
        self::assertSame([['state' => 'waiting']], $this->database->select('SELECT state FROM ticket'));
    }

    public function testATicketIsNotBlamedWhenT3IsAway(): void
    {
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch());
        $this->t3(['exit' => 1, 'err' => 'No running T3 Code server uses /x. Start T3 Code, then retry.']);

        try {
            $this->work();
            self::fail('Expected an exception.');
        } catch (CannotContinue $e) {
            self::assertStringContainsString('Start T3 Code', $e->getMessage());
        }
        self::assertSame([['state' => 'building']], $this->database->select('SELECT state FROM ticket'));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, ?TicketState, ?StuckReason, int}>
     */
    public static function threadsFoundAfterARestart(): iterable
    {
        $thread = static fn (string $status, int $questions = 0): array => ['out' => ['thread' => [
            'threadId' => 'mcp:1', 'title' => '', 'status' => $status, 'branch' => 'ticket/289', 'runCount' => 2, 'pendingRequestCount' => $questions,
        ]]];
        $away = ['exit' => 1, 'err' => 'No running T3 Code server uses /x.'];
        $result = self::built(['pr' => 351, 'summary' => '', 'try' => '', 'undone' => '']);

        yield 'still working, then done' => [[$thread('running'), $thread('running'), $thread('completed'), $result], TicketState::Testing, null, 20];
        yield 'interrupted, then resumed by T3' => [[$thread('interrupted'), $away, $thread('running'), $thread('completed'), $result], TicketState::Testing, null, 30];
        yield 'interrupted for good' => [array_fill(0, 13, $thread('interrupted')), null, StuckReason::AgentFailed, 120];
        yield 'failed' => [[$thread('failed')], null, StuckReason::AgentFailed, 0];
        yield 'asks a question' => [[$thread('running', 1)], null, StuckReason::AgentAskedQuestion, 0];
        yield 'never ends' => [array_fill(0, 4, $thread('running')), null, StuckReason::AgentTimedOut, 30];
        yield 'result is lost for good' => [[$thread('completed'), self::built(null)], TicketState::Testing, null, 0];
    }

    /**
     * @param list<array<string, mixed>> $replies
     */
    #[DataProvider('threadsFoundAfterARestart')]
    public function testABuildIsPickedUpAfterARestart(array $replies, ?TicketState $state, ?StuckReason $reason, int $waited): void
    {
        $this->database->run("UPDATE ticket SET state = 'building'");
        (new JobStore($this->database, $this->clock))->start($this->ticket, 'build', 1, 'Build it.', 'codex', 'some-model', null, $this->latest, 'mcp:1');
        $started = $this->clock->now()->getTimestamp();
        $this->gh(self::prs(self::pr()));
        $this->t3(...$replies);

        $ticket = $this->work(until: TicketState::Testing);

        self::assertSame($reason, $ticket->progress->stuckReason);
        self::assertSame($state ?? TicketState::Stuck, $ticket->progress->state);
        self::assertSame('mcp:1', $ticket->buildThread);
        self::assertSame($waited, $this->clock->now()->getTimestamp() - $started);
        self::assertStringNotContainsString('"start"', (string) file_get_contents($this->folder.'/t3.calls'), 'No second agent.');
        self::assertCount(\count($replies), $this->calls('t3'));
    }

    public function testAUsageLimitIsWaitedOut(): void
    {
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch(), self::prs(self::pr()));
        $limited = self::limited('2027-01-01T03:00:00Z');
        $done = self::thread('mcp:1', 'ticket/289', '/w');
        $this->t3(
            ['exit' => 1, 'out' => ['threadId' => 'mcp:1', 'status' => 'failed', 'error' => 'Claude usage limit reached.', 'output' => null]],
            ...array_fill(0, 37, $limited),
            ...[self::thread('mcp:1', 'ticket/289', '/w', 'running'), $done, self::built(['pr' => 351, 'summary' => '', 'try' => '', 'undone' => ''])],
        );

        $states = [];
        $ticket = $this->work($states, TicketState::Testing);

        self::assertSame(['building', 'testing'], $states, 'A limit is not a failure.');
        self::assertSame('mcp:1', $ticket->buildThread);
        self::assertCount(1, $this->pauses, 'It says so once.');
        self::assertSame('2027-01-01T03:00:00+00:00', $this->pauses[0]->resetsAt?->format('c'));
        // The time limit is 30 seconds. The three hours of waiting do not count.
        self::assertSame([['paused_seconds' => 185 * 60, 'limited_at' => null, 'outcome' => 'completed']], $this->database->select('SELECT paused_seconds, limited_at, outcome FROM job'));
        $sent = array_filter($this->calls('t3'), static fn (array $call): bool => \in_array('send', (array) $call['arguments'], true));
        self::assertCount(1, $sent, 'Nothing was sent until the thread was done.');
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function limitsThatStay(): iterable
    {
        yield 'reset time known' => ['2027-01-01T01:00:00Z', 90];
        yield 'reset time unknown' => [null, 330];
    }

    #[DataProvider('limitsThatStay')]
    public function testALimitThatStaysNeedsAPerson(?string $resetsAt, int $minutes): void
    {
        $this->database->run("UPDATE ticket SET state = 'building'");
        $jobs = new JobStore($this->database, $this->clock);
        $jobs->start($this->ticket, 'build', 1, 'Build it.', 'codex', 'some-model', null, $this->latest, 'mcp:1');
        $started = $this->clock->now()->getTimestamp();
        $this->gh();
        $this->t3(...array_fill(0, intdiv($minutes, 5) + 1, self::limited($resetsAt)));

        self::assertSame(StuckReason::UsageLimit, $this->work()->progress->stuckReason);
        self::assertSame($minutes * 60, $this->clock->now()->getTimestamp() - $started);
        self::assertStringContainsString('Resume after usage limits', $this->lastDetail());
    }

    public function testARestartDoesNotForgetWhenTheLimitResets(): void
    {
        $this->database->run("UPDATE ticket SET state = 'building'");
        $jobs = new JobStore($this->database, $this->clock);
        $job = $jobs->start($this->ticket, 'build', 1, 'Build it.', 'codex', 'some-model', null, $this->latest, 'mcp:1');
        $jobs->pause($job, 0, $this->clock->now(), $this->clock->now()->modify('+1 hour'));
        $this->clock->sleep(2 * 60 * 60);
        $this->gh();
        $this->t3(self::limited(null));

        self::assertSame(StuckReason::UsageLimit, $this->work()->progress->stuckReason);
        self::assertSame([], $this->pauses);
    }

    public function testLosingContactWithT3IsNotAFailure(): void
    {
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch());
        $this->t3(['exit' => 1, 'err' => 'socket hang up']);

        try {
            $this->work();
            self::fail('Expected an exception.');
        } catch (CannotContinue $e) {
            self::assertStringContainsString('may still be working', $e->getMessage());
        }
        self::assertSame([['outcome' => null]], $this->database->select('SELECT outcome FROM job'), 'The job stays open, so the next start looks for its agent.');
    }

    public function testAnAgentMustBeChosen(): void
    {
        $this->database->run('DELETE FROM step_setting');
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch());

        $this->expectExceptionMessage('Choose an agent for the build step first.');
        $this->work();
    }

    public function testOnlyOneRunnerAtATime(): void
    {
        $data = new DataFolder($this->folder.'/data');
        $first = new RunnerLock($data);
        $first->acquire();
        $second = new RunnerLock($data);
        try {
            $second->acquire();
            self::fail('Expected an exception.');
        } catch (CannotContinue) {
        }
        $first->release();
        $second->acquire();
        $second->release();
        $this->addToAssertionCount(1);
    }

    /**
     * Makes the ticket the one for the docs, with a branch that changes these files.
     */
    private function docs(string ...$files): void
    {
        $this->database->run("UPDATE ticket SET kind = 'docs'");
        new ProjectStore($this->database, $this->clock)->savePlan($this->project, 'A shop with [PR] in it.');
        foreach ($files as $file) {
            (new Filesystem())->dumpFile($this->folder.'/server/'.$file, 'x');
        }
        $this->shell('cd server && git add . && git commit -q -m docs');
    }

    private function testing(): void
    {
        $this->database->run("UPDATE ticket SET state = 'testing', build_thread = 'mcp:1'");
    }

    /**
     * Puts the ticket at the start of its review, which is at the commit that passed its tests. Returns that commit.
     */
    private function reviewing(): string
    {
        $this->testing();
        $this->database->run("UPDATE ticket SET state = 'reviewing', tested_commit = :commit", ['commit' => $this->head()]);
        (new StepSettingStore($this->database))->save($this->project, AgentStep::Review, new StepSetting(new AgentChoice('claudeAgent', 'reviewer'), 30));

        return $this->head();
    }

    private function ready(): void
    {
        $this->reviewing();
        $this->database->run("UPDATE ticket SET state = 'ready_for_you', reviewed = 1");
    }

    private function merging(): void
    {
        $this->reviewing();
        $this->database->run("UPDATE ticket SET state = 'merging', reviewed = 1");
    }

    /**
     * A worktree of a thread that the app started.
     */
    private function worktree(string $branch, string $thread): string
    {
        $path = $this->folder.'/worktree '.str_replace('/', '-', $branch);
        $this->shell(\sprintf('git -C shop worktree add -q -b %s %s', escapeshellarg($branch), escapeshellarg($path)));
        $jobs = new JobStore($this->database, $this->clock);
        $jobs->useThread($jobs->start($this->ticket, 'build', 1, '', 'a', 'b', null), $thread);

        return $path;
    }

    private function head(): string
    {
        return trim($this->shell('git -C server rev-parse ticket/289'));
    }

    /**
     * Makes the fake agent push a commit before it gives this reply.
     *
     * @param array<string, mixed> $reply
     *
     * @return array<string, mixed>
     */
    private function pushes(array $reply): array
    {
        return ['run' => \sprintf('git -C %s commit -q --allow-empty -m fix', escapeshellarg($this->folder.'/server'))] + $reply;
    }

    /**
     * A build job that ended this way, a ticket that got stuck, and you trying again. Returns the job.
     */
    private function stuck(TicketState $in, string $outcome, ?string $thread, string $note = ''): int
    {
        $jobs = new JobStore($this->database, $this->clock);
        $tickets = new TicketStore($this->database, $this->clock);
        $job = $jobs->start($this->ticket, 'build', 1, 'Do it.', 'codex', 'some-model', null);
        if (null !== $thread) {
            $jobs->useThread($job, $thread);
        }
        $jobs->finish($job, $outcome, null);
        $ticket = $tickets->advance($tickets->get($this->ticket), new TicketProgress(TicketState::Stuck, stuckReason: StuckReason::AgentFailed, stuckIn: $in), new Happening(TicketEvent::AgentFailed, buildThread: $thread));
        $event = '' === $note ? TicketEvent::YouRetried : TicketEvent::YouSentNotes;
        $tickets->advance($ticket, (new TicketMachine())->next($ticket->progress, $event, new TicketRules(true))->progress, new Happening($event, $note));

        return $job;
    }

    private function addProject(): void
    {
        $projects = new ProjectStore($this->database, $this->clock);
        $this->project = $projects->add('Shop', 'example/shop', $this->folder.'/shop', 'someone');
        $this->ticket = $projects->addTicket($this->project, 289, 'Retry failed payments', null);
        (new StepSettingStore($this->database))->save($this->project, AgentStep::Build, new StepSetting(new AgentChoice('codex', 'some-model', ['reasoningEffort' => 'high']), 30));
    }

    /**
     * @param list<string> $states
     */
    private function work(array &$states = [], ?TicketState $until = TicketState::Reviewing, bool $approved = false): Ticket
    {
        $gitHub = new GitHub(__DIR__.'/../Fake/gh', $this->clock);
        $prs = new PullRequests($gitHub, new Git());
        $agents = new AgentWork(new T3(__DIR__.'/../Fake/t3'), new JobStore($this->database, $this->clock), new TicketStore($this->database, $this->clock), new StepSettingStore($this->database), $this->clock, $this->events);
        $prompts = new PromptWriter(new StepSettingStore($this->database), new ProjectStore($this->database, $this->clock), $gitHub, new Computer(), new JobStore($this->database, $this->clock));
        $tickets = new TicketStore($this->database, $this->clock);
        $runner = new TicketRunner(
            $tickets,
            new TicketMachine(),
            new BuildStep($gitHub, $prs, new Git(), $agents, $prompts),
            new TestStep($gitHub, $prs, $this->clock),
            new FixTestsStep($gitHub, $prs, $agents, $prompts, new FailedLogs($gitHub)),
            new ReviewStep($gitHub, $prs, $agents, new FindingStore($this->database), $prompts),
            new FixReviewStep($gitHub, $prs, $agents, new FindingStore($this->database), $prompts),
            new MergeStep($gitHub, $prs, new Worktrees(new JobStore($this->database, $this->clock), new T3(__DIR__.'/../Fake/t3'), new Git())),
            new FixConflictStep($prs, $agents, $prompts),
        );

        try {
            return $runner->run($this->ticket, static function (Ticket $ticket) use (&$states, $until): void {
                $states[] = $ticket->progress->state->value;
                if ($until === $ticket->progress->state) {
                    throw new \UnexpectedValueException('Far enough');
                }
            }, new FixedOrders(StopAt::Pr), $approved);
        } catch (\UnexpectedValueException) {
            return $tickets->get($this->ticket);
        }
    }

    /**
     * @param list<array<string, mixed>> $blockers
     *
     * @return array<string, mixed>
     */
    private static function issue(array $blockers = []): array
    {
        return ['out' => [
            'number' => 289, 'title' => 'Retry failed payments', 'body' => 'Payments fail sometimes.', 'state' => 'OPEN', 'labels' => [], 'parent' => null,
            'blockedBy' => ['totalCount' => \count($blockers), 'nodes' => $blockers],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function defaultBranch(): array
    {
        return ['out' => ['defaultBranchRef' => ['name' => 'main']]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function pr(string $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): array
    {
        return ['number' => 351, 'state' => 'OPEN', 'headRefOid' => $commit, 'url' => 'https://pr', 'mergeable' => 'MERGEABLE', 'isCrossRepository' => false];
    }

    /**
     * @param array<string, mixed> ...$prs
     *
     * @return array<string, mixed>
     */
    private static function prs(array ...$prs): array
    {
        return ['out' => $prs];
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function checks(?string $result = null): array
    {
        $run = ['id' => 5, 'name' => 'test', 'status' => 'in_progress' === $result ? $result : 'completed', 'conclusion' => $result, 'html_url' => 'https://run', 'app' => ['slug' => 'github-actions']];

        return [['out' => [['check_runs' => null === $result ? [] : [$run]]]], ['out' => [['statuses' => []]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function thread(string $id, string $branch, string $worktree, string $status = 'completed'): array
    {
        return ['out' => ['thread' => ['threadId' => $id, 'title' => '', 'status' => $status, 'branch' => $branch, 'worktreePath' => $worktree]]];
    }

    /**
     * A thread whose last run failed on a usage limit.
     *
     * @return array<string, mixed>
     */
    private static function limited(?string $resetsAt): array
    {
        return ['out' => [
            'thread' => ['threadId' => 'mcp:1', 'title' => '', 'status' => 'failed', 'branch' => 'ticket/289', 'snoozedUntil' => $resetsAt],
            'error' => 'Claude usage limit reached. Send the message again once the limit resets.',
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function merged(bool $inAList = false): array
    {
        $pr = ['state' => 'MERGED'] + self::pr();

        return ['out' => $inAList ? [$pr] : $pr];
    }

    /**
     * What gh says when the app tries to merge a PR that conflicts.
     *
     * @return list<array<string, mixed>>
     */
    private function conflict(): array
    {
        return [self::prs(self::pr()), ['exit' => 1, 'err' => 'not mergeable'], ['out' => ['headRefOid' => $this->head(), 'mergeable' => 'CONFLICTING'] + self::pr()]];
    }

    /**
     * @param array<string, mixed>|null $output
     *
     * @return array<string, mixed>
     */
    private static function built(?array $output, string $thread = 'mcp:1'): array
    {
        return ['out' => ['threadId' => $thread, 'status' => 'completed', 'reply' => 'Done.', 'error' => null, 'output' => $output]];
    }

    /**
     * @param array<string, mixed> ...$replies
     */
    private function gh(array ...$replies): void
    {
        file_put_contents($this->folder.'/gh', json_encode($replies, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> ...$replies
     */
    private function t3(array ...$replies): void
    {
        file_put_contents($this->folder.'/t3', json_encode($replies, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<mixed>>
     */
    private function calls(string $program): array
    {
        return array_map(
            static fn (string $line): array => (array) json_decode($line, true),
            file($this->folder.'/'.$program.'.calls', \FILE_IGNORE_NEW_LINES) ?: [],
        );
    }

    private function lastDetail(): string
    {
        return (string) ($this->database->select('SELECT detail FROM history ORDER BY id DESC LIMIT 1')[0]['detail'] ?? '');
    }

    private function shell(string $command): string
    {
        return Process::fromShellCommandline($command, $this->folder)->mustRun()->getOutput();
    }
}
