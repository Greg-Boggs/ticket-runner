<?php

declare(strict_types=1);

namespace App\Tests\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\Runner\AgentStep;
use App\Runner\BuildStep;
use App\Runner\CannotContinue;
use App\Runner\RunnerLock;
use App\Runner\StepSetting;
use App\Runner\TestStep;
use App\Runner\Ticket;
use App\Runner\TicketRunner;
use App\Storage\Database;
use App\Storage\DataFolder;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\Storage\TicketStore;
use App\T3\AgentChoice;
use App\T3\T3;
use App\Ticket\StuckReason;
use App\Ticket\TicketMachine;
use App\Ticket\TicketState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class TicketRunnerTest extends TestCase
{
    private const string COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $folder;
    private string $latest;
    private Database $database;
    private MockClock $clock;
    private int $project;
    private int $ticket;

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

        $this->clock = new MockClock('2027-01-01');
        $this->database = new Database(new DataFolder($this->folder.'/data'), __DIR__.'/../../migrations');
        $this->addProject();
    }

    protected function tearDown(): void
    {
        unset($_ENV['FAKE_GH'], $_ENV['FAKE_T3'], $_ENV['FAKE_GH_ACCOUNTS']);
        (new Filesystem())->remove($this->folder);
    }

    public function testATicketIsBuiltAndTested(): void
    {
        $this->gh(self::issue(), self::prs(), self::issue(), self::defaultBranch(), self::prs(self::pr()), self::prs(self::pr()), ...self::checks('in_progress'), ...[self::prs(self::pr())], ...self::checks('success'));
        $this->t3(self::built(['pr' => 351, 'summary' => 'Did it.', 'undone' => '']));

        $states = [];
        $ticket = $this->work($states);

        self::assertSame(['building', 'testing', 'reviewing'], $states);
        self::assertSame(351, $ticket->prNumber);
        self::assertSame('mcp:1', $ticket->buildThread);
        self::assertSame(self::COMMIT, $ticket->testedCommit);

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
        $this->t3(self::built(['pr' => 351, 'summary' => 'Did it.', 'undone' => '']));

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
        self::assertSame(self::COMMIT, $ticket->testedCommit);
    }

    public function testAShortGitHubOutageIsWaitedOut(): void
    {
        $this->database->run("UPDATE ticket SET state = 'testing'");
        $this->gh(['exit' => 1, 'err' => 'HTTP 502'], self::prs(self::pr()), ['exit' => 1, 'err' => 'HTTP 502'], self::prs(self::pr()), ...self::checks('failure'));

        self::assertSame(TicketState::FixingTests, $this->work()->progress->state);
        self::assertSame('test https://run', $this->lastDetail());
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
        $this->gh(self::issue([['number' => 12, 'state' => 'OPEN']]));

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

    public function testAnAgentMustBeChosen(): void
    {
        $this->database->run('DELETE FROM step_setting');
        $this->gh(self::issue(), self::prs());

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
    private function work(array &$states = []): Ticket
    {
        $gitHub = new GitHub(__DIR__.'/../Fake/gh', $this->clock);
        $build = new BuildStep($gitHub, new T3(__DIR__.'/../Fake/t3'), new Git(), new JobStore($this->database, $this->clock), new StepSettingStore($this->database));
        $runner = new TicketRunner(new TicketStore($this->database, $this->clock), new TicketMachine(), $build, new TestStep($gitHub, $this->clock));

        return $runner->run($this->ticket, static function (Ticket $ticket) use (&$states): void {
            $states[] = $ticket->progress->state->value;
        });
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
    private static function pr(): array
    {
        return ['number' => 351, 'state' => 'OPEN', 'headRefOid' => self::COMMIT, 'url' => 'https://pr', 'mergeable' => 'MERGEABLE', 'isCrossRepository' => false];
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
     * @param array<string, mixed>|null $output
     *
     * @return array<string, mixed>
     */
    private static function built(?array $output): array
    {
        return ['out' => ['threadId' => 'mcp:1', 'status' => 'completed', 'reply' => 'Done.', 'error' => null, 'output' => $output]];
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
