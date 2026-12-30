<?php

declare(strict_types=1);

namespace App\Tests\T3;

use App\T3\AgentChoice;
use App\T3\Outcome;
use App\T3\OutcomeKind;
use App\T3\T3;
use App\T3\T3Exception;
use App\T3\ThreadStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The replies are copied from t3 0.1.17, except where a comment says otherwise.
 */
final class T3Test extends TestCase
{
    private const array SCHEMA = ['type' => 'object', 'required' => ['pr'], 'properties' => ['pr' => ['type' => 'integer']]];

    private string $script;

    protected function setUp(): void
    {
        $this->script = (string) tempnam(sys_get_temp_dir(), 'fake-t3-');
        // Process passes on $_ENV, but not variables set with putenv().
        $_ENV['FAKE_T3'] = $this->script;
    }

    protected function tearDown(): void
    {
        unset($_ENV['FAKE_T3']);
        @unlink($this->script);
        @unlink($this->script.'.calls');
    }

    public function testStartPassesEverythingOn(): void
    {
        $outcome = $this->start(['out' => ['threadId' => 'mcp:1', 'status' => 'completed', 'reply' => 'Done.', 'error' => null, 'output' => ['pr' => 7]]]);

        self::assertEquals(new Outcome(OutcomeKind::Completed, 'mcp:1', ['pr' => 7], 'Done.'), $outcome);

        $call = $this->calls()[0];
        self::assertSame("Do the ticket.\n--not-a-flag \"quoted\" \$HOME", $call['input']);
        self::assertSame(self::SCHEMA, $call['schema']);
        self::assertIsArray($call['arguments']);
        $arguments = array_values(array_filter($call['arguments'], is_string(...)));
        self::assertSame([
            'thread', 'start', '/shop', '-', '--title', 'Job 3', '--worktree', 'origin/main', '--branch', 'ticket/289',
            '--provider', 'codex', '--model', 'some-model', '--option', 'reasoningEffort=high', '--output-schema',
        ], \array_slice($arguments, 0, 17));
        self::assertSame(['--wait', '--json'], \array_slice($arguments, 18));
        self::assertFileDoesNotExist($arguments[17]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, OutcomeKind}>
     */
    public static function outcomes(): iterable
    {
        $done = ['threadId' => 'mcp:1', 'status' => 'completed', 'reply' => 'Done.', 'error' => null];

        yield 'no result' => [['out' => $done], OutcomeKind::BadResult];
        yield 'result with a field missing' => [['out' => [...$done, 'output' => ['other' => 1]]], OutcomeKind::BadResult];
        yield 'result that is not an object' => [['out' => [...$done, 'output' => 'pr 7']], OutcomeKind::BadResult];
        yield 'question' => [['exit' => 2, 'out' => ['threadId' => 'mcp:1', 'status' => 'waiting', 'reply' => null, 'error' => null], 'err' => 'Thread mcp:1 is waiting for an answer.'], OutcomeKind::AskedQuestion];
        // Not seen for real yet. The help text says a failed run exits 1.
        yield 'failed run' => [['exit' => 1, 'out' => ['threadId' => 'mcp:1', 'status' => 'failed', 'reply' => null, 'error' => 'The connection was lost.']], OutcomeKind::Failed];
        yield 'usage limit' => [['exit' => 1, 'out' => ['threadId' => 'mcp:1', 'status' => 'failed', 'reply' => null, 'error' => 'You’ve hit your usage limit.']], OutcomeKind::UsageLimit];
        yield 'success and failure at once' => [['exit' => 1, 'out' => [...$done, 'output' => ['pr' => 7]]], OutcomeKind::Unknown];

        yield 'unknown model' => [['exit' => 1, 'err' => 'Model x is not advertised by provider codex. Advertised models: gpt-6-luna.'], OutcomeKind::Refused];
        yield 'unknown effort' => [['exit' => 1, 'err' => 'Model gpt-6-luna on provider codex rejected options: Option reasoningEffort must be one of: low, high.'], OutcomeKind::Refused];
        yield 'agent turned off' => [['exit' => 1, 'err' => 'Provider instance "cursor" is disabled for project 1.'], OutcomeKind::Refused];
        yield 'unknown base' => [['exit' => 1, 'err' => 'Base ref "nope" does not resolve to a commit in project "Shop" (/shop). No thread was created.'], OutcomeKind::Refused];
        yield 'branch exists' => [['exit' => 1, 'err' => 'Branch "ticket/289" already exists in project "Shop". No thread was created.'], OutcomeKind::Refused];
        yield 'unknown project' => [['exit' => 1, 'err' => "No T3 Code project matches '/shop'. Pass a project id or a path inside a project."], OutcomeKind::Refused];
        yield 'T3 is not running' => [['exit' => 1, 'err' => 'No running T3 Code server uses /home/x/.t3. Start T3 Code, then retry.'], OutcomeKind::Refused];

        yield 'T3 went away' => [['exit' => 1, 'err' => 'Could not reach the T3 Code server at http://127.0.0.1:1. fetch failed'], OutcomeKind::Unknown];
        yield 'nothing at all' => [[], OutcomeKind::Unknown];
        yield 'half a reply' => [['out' => '{"threadId":"mcp:1","status":"comp'], OutcomeKind::Unknown];
    }

    /**
     * @param array<string, mixed> $reply
     */
    #[DataProvider('outcomes')]
    public function testOnlyAFullResultCountsAsSuccess(array $reply, OutcomeKind $expected): void
    {
        $outcome = $this->start($reply);

        self::assertSame($expected, $outcome->kind);
        self::assertNull($outcome->result);
        self::assertNotSame('', $outcome->message);
    }

    public function testATimeLimit(): void
    {
        $this->script(['sleep' => 5]);

        self::assertSame(OutcomeKind::TimedOut, $this->t3()->send('mcp:1', 'Hi', self::SCHEMA, 1)->kind);
    }

    public function testAMissingProgram(): void
    {
        $outcome = (new T3('/no/such/t3'))->send('mcp:1', 'Hi', self::SCHEMA, 5);

        self::assertSame(OutcomeKind::Unknown, $outcome->kind);
        self::assertSame('mcp:1', $outcome->threadId);
    }

    public function testWorkspaceRefusalDoesNotLookLikeLostContact(): void
    {
        $error = "Couldn't recreate the missing workspace of thread mcp:1, so the message was not sent. The recipes/example folder holds a separate checkout instead of the thread's worktree. Move it away and try again.";
        $this->script(['exit' => 1, 'err' => $error]);

        $outcome = $this->t3()->send('mcp:1', 'Fix the tests.', self::SCHEMA, 5);

        self::assertSame(OutcomeKind::Refused, $outcome->kind);
        self::assertSame($error, $outcome->message);
    }

    public function testShow(): void
    {
        $this->script(self::thread('mcp:1', 'Job 3', 'ticket/289', ['status' => 'running', 'pendingRequestCount' => 1]));

        $thread = $this->t3()->show('mcp:1');

        self::assertSame(ThreadStatus::Running, $thread->status);
        self::assertTrue($thread->status->isWorking());
        self::assertTrue($thread->hasQuestion);
        self::assertSame('ticket/289', $thread->branch);
        self::assertSame('full-access', $thread->permissionMode);
    }

    public function testShowExplainsProblems(): void
    {
        $this->script(['exit' => 1, 'err' => 'Thread nope is no longer available.']);
        try {
            $this->t3()->show('nope');
            self::fail('Expected an exception.');
        } catch (T3Exception $e) {
            self::assertSame('Thread nope is no longer available.', $e->getMessage());
        }

        $this->script(self::thread('mcp:1', 'Job 3', null, ['status' => 'levitating']));
        $this->expectExceptionMessage('unknown thread status "levitating"');
        $this->t3()->show('mcp:1');
    }

    public function testFindChecksTheBranchToo(): void
    {
        $list = ['out' => [
            ['threadId' => 'mcp:9', 'title' => 'Something else', 'branch' => null],
            ['threadId' => 'mcp:1', 'title' => 'Job 3', 'branch' => null],
            ['threadId' => 'mcp:2', 'title' => 'Job 3', 'branch' => null],
        ]];
        $this->script($list, self::thread('mcp:1', 'Job 3', 'other'), self::thread('mcp:2', 'Job 3', 'ticket/289'));
        self::assertSame('mcp:2', $this->t3()->find('/shop', 'Job 3', 'ticket/289')?->id);

        $this->script(['out' => []]);
        self::assertNull($this->t3()->find('/shop', 'Job 3', 'ticket/289'));
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private static function thread(string $id, string $title, ?string $branch, array $more = []): array
    {
        return ['out' => ['thread' => [
            'threadId' => $id, 'title' => $title, 'link' => 'https://app.t3.codes/threads/x', 'status' => 'completed', 'runtimeMode' => 'full-access',
            'branch' => $branch, 'worktreePath' => '/worktrees/x', 'runCount' => 1, 'pendingRequestCount' => 0, ...$more,
        ], 'messages' => [], 'error' => null]];
    }

    /**
     * @param array<string, mixed> $reply
     */
    private function start(array $reply): Outcome
    {
        $this->script($reply);

        return $this->t3()->start(
            '/shop', 'Job 3', "Do the ticket.\n--not-a-flag \"quoted\" \$HOME",
            new AgentChoice('codex', 'some-model', ['reasoningEffort' => 'high']),
            'origin/main', 'ticket/289', self::SCHEMA, 30,
        );
    }

    private function t3(): T3
    {
        return new T3(__DIR__.'/../Fake/t3');
    }

    /**
     * @param array<string, mixed> ...$replies
     */
    private function script(array ...$replies): void
    {
        file_put_contents($this->script, json_encode($replies, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<mixed>>
     */
    private function calls(): array
    {
        return array_map(
            static fn (string $line): array => (array) json_decode($line, true),
            file($this->script.'.calls', \FILE_IGNORE_NEW_LINES) ?: [],
        );
    }
}
