<?php

declare(strict_types=1);

namespace App\Tests\GitHub;

use App\GitHub\Checks;
use App\GitHub\CheckState;
use App\GitHub\Epic;
use App\GitHub\FailedCheck;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\GitHub\Issue;
use App\GitHub\ListedTicket;
use App\GitHub\MergeResult;
use App\GitHub\PullRequestState;
use App\GitHub\Repository;
use App\GitHub\SubIssue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class GitHubTest extends TestCase
{
    private const string COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $script;

    protected function setUp(): void
    {
        $this->script = (string) tempnam(sys_get_temp_dir(), 'fake-gh-');
        $_ENV['FAKE_GH'] = $this->script;
        $_ENV['FAKE_GH_ACCOUNTS'] = '{"work":"work-token","home":"home-token"}';
        $_ENV['GH_TOKEN'] = 'token-of-the-active-account';
    }

    protected function tearDown(): void
    {
        unset($_ENV['FAKE_GH'], $_ENV['FAKE_GH_ACCOUNTS'], $_ENV['GH_TOKEN']);
        @unlink($this->script);
        @unlink($this->script.'.calls');
    }

    public function testAnIssueWithItsOpenBlockers(): void
    {
        $this->script(['out' => [
            'number' => 16, 'title' => 'Build it', 'body' => 'Why', 'state' => 'OPEN', 'labels' => [['name' => 'bug']], 'parent' => ['number' => 2],
            'blockedBy' => ['totalCount' => 3, 'nodes' => [
                ['number' => 15, 'state' => 'CLOSED', 'url' => 'https://github.com/example/shop/issues/15'],
                ['number' => 12, 'state' => 'OPEN', 'url' => 'https://github.com/Example/shop/issues/12'],
                ['number' => 12, 'state' => 'OPEN', 'url' => 'https://github.com/other/repo/issues/12'],
            ]],
        ]]);

        self::assertEquals(new Issue(16, 'Build it', 'Why', true, ['bug'], 2, ['#12', 'other/repo#12']), $this->github()->issue(self::repository(), 16));
    }

    public function testBlockersThatGitHubDidNotListAreNotIgnored(): void
    {
        $this->script(['out' => [
            'number' => 16, 'title' => 'Build it', 'body' => '', 'state' => 'OPEN', 'labels' => [], 'parent' => null,
            'blockedBy' => ['totalCount' => 101, 'nodes' => []],
        ]]);

        $this->expectException(GitHubException::class);
        $this->github()->issue(self::repository(), 16);
    }

    public function testEpicsWithTheirOpenTickets(): void
    {
        $issue = static fn (int $number, array $more = []): array => $more + [
            'number' => $number, 'title' => 'Ticket '.$number, 'state' => 'OPEN', 'author' => null, 'repository' => ['nameWithOwner' => 'Example/shop'],
            'labels' => ['nodes' => []], 'blockedBy' => ['totalCount' => 0, 'nodes' => []],
        ];
        $page = static fn (int $number, array $nodes): array => ['data' => ['repository' => ['nameWithOwner' => 'Example/shop', 'issues' => ['nodes' => [
            ['number' => $number, 'title' => 'Epic '.$number, 'subIssues' => ['totalCount' => \count($nodes), 'nodes' => $nodes]],
        ]]]]];
        $this->script(['out' => [
            $page(1, [
                $issue(3, ['blockedBy' => ['totalCount' => 3, 'nodes' => [['number' => 2, 'state' => 'CLOSED', 'repository' => ['nameWithOwner' => 'Example/shop']], ['number' => 9, 'state' => 'OPEN', 'repository' => ['nameWithOwner' => 'Example/shop']], null]]]),
                $issue(4, ['state' => 'CLOSED']),
                $issue(5, ['repository' => ['nameWithOwner' => 'other/repo']]),
                $issue(6, ['labels' => ['nodes' => [['name' => 'epic']]]]),
            ]),
            $page(6, [$issue(7, ['author' => ['login' => 'someone']])]),
            $page(8, [$issue(9, ['state' => 'CLOSED'])]),
            $page(10, []),
        ]]);

        self::assertEquals([
            new Epic(1, 'Epic 1', [new SubIssue(3, 'Ticket 3', null, ['#9', 'an issue that GitHub did not show'])]),
            new Epic(6, 'Epic 6', [new SubIssue(7, 'Ticket 7', 'someone')]),
            new Epic(8, 'Epic 8', []),
            new Epic(10, 'Epic 10', [], true),
        ], $this->github()->epics(new Repository('example/shop', 'home')));
    }

    public function testOpenTicketsWithoutTheEpics(): void
    {
        $this->script(['tickets' => true, 'out' => [
            ['number' => 3, 'title' => 'Three', 'labels' => [['name' => 'bug']]],
            ['number' => 2, 'title' => 'Two', 'labels' => []],
            ['number' => 1, 'title' => 'One', 'labels' => [['name' => 'epic']]],
        ]]);

        self::assertEquals([new ListedTicket(3, 'Three'), new ListedTicket(2, 'Two')], $this->github()->tickets(self::repository()));
        self::assertStringContainsString('"--state","open"', (string) json_encode($this->calls()[0]['arguments']));
    }

    public function testEveryCallUsesTheProjectsAccount(): void
    {
        $this->script(['out' => []], ['out' => []]);
        $this->github()->pullRequestFor(self::repository('home'), 'ticket/1');
        $this->github()->pullRequestFor(self::repository('work'), 'ticket/1');

        self::assertSame(['home-token', 'work-token'], array_column($this->calls(), 'token'));

        $this->expectExceptionMessage('The GitHub account "nobody" is not signed in.');
        $this->github()->pullRequestFor(self::repository('nobody'), 'ticket/1');
    }

    public function testAPullRequestFromAForkIsNeverUsed(): void
    {
        $this->script(['out' => [self::pr(9, 'OPEN', ['isCrossRepository' => true])]]);
        self::assertNull($this->github()->pullRequestFor(self::repository(), 'ticket/1'));

        $this->script(['out' => [self::pr(9, 'OPEN', ['isCrossRepository' => true]), self::pr(4, 'MERGED'), self::pr(7, 'CLOSED')]]);
        self::assertSame(7, $this->github()->pullRequestFor(self::repository(), 'ticket/1')?->number);
    }

    public function testTheOpenPullRequestWins(): void
    {
        $this->script(['out' => [self::pr(9, 'CLOSED'), self::pr(4, 'OPEN')]]);
        $pr = $this->github()->pullRequestFor(self::repository(), 'ticket/1');
        self::assertSame(4, $pr?->number);
        self::assertSame(PullRequestState::Open, $pr->state);

        $this->script(['out' => [self::pr(9, 'OPEN'), self::pr(4, 'OPEN')]]);
        $this->expectExceptionMessage('more than one open PR');
        $this->github()->pullRequestFor(self::repository(), 'ticket/1');
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, list<array<string, mixed>>, Checks}>
     */
    public static function checkResults(): iterable
    {
        $run = static fn (?string $conclusion, string $app = 'github-actions'): array => [
            'id' => 5, 'name' => 'test', 'status' => null === $conclusion ? 'in_progress' : 'completed', 'conclusion' => $conclusion, 'html_url' => 'https://run', 'app' => ['slug' => $app],
        ];
        $status = static fn (string $state): array => ['context' => 'old-ci', 'state' => $state, 'target_url' => null];

        yield 'nothing' => [[], [], new Checks(CheckState::None)];
        yield 'passed' => [[$run('success'), $run('skipped'), $run('neutral')], [], new Checks(CheckState::Passed)];
        yield 'still running' => [[$run('success'), $run(null)], [], new Checks(CheckState::Pending)];
        yield 'waits for all, even after a failure' => [[$run('failure'), $run(null)], [], new Checks(CheckState::Pending)];
        yield 'failed' => [[$run('success'), $run('failure')], [], new Checks(CheckState::Failed, [new FailedCheck('test', 'https://run', 5)])];
        yield 'cancelled is not a pass' => [[$run('cancelled', 'other-app')], [], new Checks(CheckState::Failed, [new FailedCheck('test', 'https://run', null)])];
        yield 'only an old status' => [[], [$status('success')], new Checks(CheckState::Passed)];
        yield 'old status pending' => [[$run('success')], [$status('pending')], new Checks(CheckState::Pending)];
        yield 'old status failed' => [[$run('success')], [$status('error')], new Checks(CheckState::Failed, [new FailedCheck('old-ci', '', null)])];
    }

    /**
     * @param list<array<string, mixed>> $runs
     * @param list<array<string, mixed>> $statuses
     */
    #[DataProvider('checkResults')]
    public function testChecks(array $runs, array $statuses, Checks $expected): void
    {
        // Two pages, to prove that later pages count.
        $this->script(['out' => [['check_runs' => []], ['check_runs' => $runs]]], ['out' => [['statuses' => $statuses]]]);

        self::assertEquals($expected, $this->github()->checks(self::repository(), self::COMMIT));
        self::assertStringContainsString(self::COMMIT, (string) json_encode($this->calls()[0]['arguments']));
    }

    public function testAFailureToAskIsNotAnAnswer(): void
    {
        $this->script(['exit' => 1, 'err' => 'HTTP 502']);

        $this->expectExceptionMessage('HTTP 502');
        $this->github()->checks(self::repository(), self::COMMIT);
    }

    public function testLogs(): void
    {
        $this->script(['out' => "\e[37;41mline 1\e[0m\n\e]0;title\x07line 2 [ok]"]);
        self::assertSame("line 1\nline 2 [ok]", $this->github()->log(self::repository(), new FailedCheck('test', '', 5)));
        self::assertNull($this->github()->log(self::repository(), new FailedCheck('other', '', null)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<array<string, mixed>>, MergeResult}>
     */
    public static function merges(): iterable
    {
        $refused = ['exit' => 1, 'err' => 'GraphQL: Head branch was modified. Review and try the merge again. (mergePullRequest)'];

        yield 'merged' => [[], [self::pr(4, 'MERGED')], MergeResult::Merged];
        yield 'merged, but gh lost the connection' => [['exit' => 1, 'err' => 'timeout'], [self::pr(4, 'MERGED')], MergeResult::Merged];
        yield 'gh is happy, but nothing merged' => [[], [self::pr(4, 'OPEN')], MergeResult::Refused];
        yield 'pushed to' => [$refused, [self::pr(4, 'OPEN', ['headRefOid' => self::OTHER])], MergeResult::HeadMoved];
        yield 'conflict' => [$refused, [self::pr(4, 'OPEN', ['mergeable' => 'CONFLICTING'])], MergeResult::Conflict];
        yield 'conflict, after GitHub thinks about it' => [$refused, [self::pr(4, 'OPEN', ['mergeable' => 'UNKNOWN']), self::pr(4, 'OPEN', ['mergeable' => 'CONFLICTING'])], MergeResult::Conflict];
        yield 'needs approval' => [$refused, [self::pr(4, 'OPEN')], MergeResult::Refused];
        yield 'closed' => [$refused, [self::pr(4, 'CLOSED')], MergeResult::Refused];
        yield 'never decided' => [$refused, array_fill(0, 5, self::pr(4, 'OPEN', ['mergeable' => 'UNKNOWN'])), MergeResult::Refused];
    }

    /**
     * @param array<string, mixed>       $reply
     * @param list<array<string, mixed>> $views
     */
    #[DataProvider('merges')]
    public function testMerge(array $reply, array $views, MergeResult $expected): void
    {
        $this->script($reply, ...array_map(static fn (array $pr): array => ['out' => $pr], $views));

        self::assertSame($expected, $this->github()->merge(self::repository(), 4, self::COMMIT)->result);
        self::assertSame(
            ['pr', 'merge', '4', '--repo', 'example/shop', '--squash', '--match-head-commit', self::COMMIT],
            $this->calls()[0]['arguments'],
        );
    }

    public function testAReviewIsPostedOnce(): void
    {
        $this->script(['out' => [[['body' => 'Something else']], [['body' => null]]]], []);
        $this->github()->postReview(self::repository(), 4, str_repeat('a', 40), 'review of #1', 'Ask @someone, or a@b.');

        $post = $this->calls()[1];
        self::assertSame(['api', '--method', 'POST', 'repos/example/shop/pulls/4/reviews', '-f', 'event=COMMENT', '-f', 'commit_id='.str_repeat('a', 40), '-F', 'body=@-'], $post['arguments']);
        self::assertSame("Ask @\u{200B}someone, or a@\u{200B}b.\n\n<!-- ticket-runner: review of #1 -->", $post['input']);

        // The fake fails on a second call, which would be the post.
        $this->script(['out' => [[['body' => $post['input']]]]]);
        $this->github()->postReview(self::repository(), 4, str_repeat('a', 40), 'review of #1', 'Again');
    }

    public function testAMergeNeedsAFullCommit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->github()->merge(self::repository(), 4, 'aaaaaaa');
    }

    public function testRepositoryNamesAreChecked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Repository('example/shop/../../user', 'home');
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private static function pr(int $number, string $state, array $more = []): array
    {
        return ['number' => $number, 'state' => $state, 'headRefOid' => self::COMMIT, 'url' => 'https://pr', 'mergeable' => 'MERGEABLE', 'isCrossRepository' => false, ...$more];
    }

    private static function repository(string $account = 'home'): Repository
    {
        return new Repository('example/shop', $account);
    }

    private function github(): GitHub
    {
        return new GitHub(__DIR__.'/../Fake/gh', new MockClock());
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
