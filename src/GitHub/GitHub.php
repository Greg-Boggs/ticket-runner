<?php

declare(strict_types=1);

namespace App\GitHub;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * The only class that runs the gh command.
 *
 * Every method throws GitHubException when GitHub cannot be asked, so a failure is never mistaken for an answer.
 */
final readonly class GitHub
{
    private const int TIME_LIMIT = 60;

    /** GitHub allows 65,536 characters. */
    private const int MAX_POST = 60_000;

    /** Conclusions that let a PR through, as GitHub itself treats them. */
    private const array PASSING = ['success', 'neutral', 'skipped'];

    public function __construct(
        #[Autowire('%env(GH_COMMAND)%')]
        private string $command,
        private ClockInterface $clock,
    ) {
    }

    public function issue(Repository $repository, int $number): Issue
    {
        $data = $this->json($repository, ['issue', 'view', (string) $number, '--repo', $repository->name, '--json', 'number,title,body,state,labels,parent,blockedBy']);

        $blockedBy = self::map($data['blockedBy'] ?? null);
        $blockers = self::rows($blockedBy['nodes'] ?? null);
        if (self::int($blockedBy, 'totalCount') !== \count($blockers)) {
            throw new GitHubException(\sprintf('GitHub did not list every issue that blocks #%d.', $number));
        }
        $open = array_filter($blockers, static fn (array $blocker): bool => 'CLOSED' !== self::text($blocker, 'state'));
        $parent = \is_array($data['parent'] ?? null) ? self::int(self::map($data['parent']), 'number') : null;

        return new Issue(
            self::int($data, 'number'),
            self::text($data, 'title'),
            self::text($data, 'body'),
            'OPEN' === self::text($data, 'state'),
            array_map(static fn (array $label): string => self::text($label, 'name'), self::rows($data['labels'] ?? null)),
            $parent,
            array_values(array_map(static fn (array $blocker): int => self::int($blocker, 'number'), $open)),
        );
    }

    public function defaultBranch(Repository $repository): string
    {
        $data = $this->json($repository, ['repo', 'view', $repository->name, '--json', 'defaultBranchRef']);

        return self::text(self::map($data['defaultBranchRef'] ?? null), 'name');
    }

    /**
     * Finds the PR for a branch of this repository. An open PR wins, then the newest one.
     *
     * PRs from forks are ignored. Otherwise a stranger could use the branch name of a ticket and have their PR merged.
     */
    public function pullRequestFor(Repository $repository, string $branch): ?PullRequest
    {
        $rows = self::rows($this->json($repository, [
            'pr', 'list', '--repo', $repository->name, '--head', $branch, '--state', 'all', '--limit', '100',
            '--json', 'number,state,headRefOid,url,mergeable,isCrossRepository',
        ]));
        $found = [];
        foreach ($rows as $row) {
            if (!\is_bool($row['isCrossRepository'] ?? null)) {
                throw new GitHubException('GitHub did not say whether a PR comes from a fork.');
            }
            if (!$row['isCrossRepository']) {
                $found[] = self::pullRequest($row);
            }
        }
        $open = array_values(array_filter($found, static fn (PullRequest $pr): bool => PullRequestState::Open === $pr->state));
        if (\count($open) > 1) {
            throw new GitHubException(\sprintf('There is more than one open PR for the branch "%s".', $branch));
        }
        usort($found, static fn (PullRequest $a, PullRequest $b): int => $b->number <=> $a->number);

        return $open[0] ?? $found[0] ?? null;
    }

    /**
     * Reports on one exact commit, so results from before a push never count.
     */
    public function checks(Repository $repository, string $commit): Checks
    {
        self::requireCommit($commit);
        $pending = false;
        $total = 0;
        $failed = [];

        $path = \sprintf('repos/%s/commits/%s', $repository->name, $commit);
        foreach (self::rows($this->json($repository, ['api', '--paginate', '--slurp', $path.'/check-runs?per_page=100'])) as $page) {
            foreach (self::rows($page['check_runs'] ?? null) as $run) {
                ++$total;
                if ('completed' !== self::text($run, 'status')) {
                    $pending = true;
                } elseif (!\in_array(self::text($run, 'conclusion'), self::PASSING, true)) {
                    $isActions = 'github-actions' === (self::map($run['app'] ?? null)['slug'] ?? null);
                    $failed[] = new FailedCheck(self::text($run, 'name'), self::text($run, 'html_url'), $isActions ? self::int($run, 'id') : null);
                }
            }
        }
        // Older services report through commit statuses, which are a separate list.
        foreach (self::rows($this->json($repository, ['api', '--paginate', '--slurp', $path.'/status?per_page=100'])) as $page) {
            foreach (self::rows($page['statuses'] ?? null) as $status) {
                ++$total;
                match (self::text($status, 'state')) {
                    'success' => null,
                    'pending' => $pending = true,
                    default => $failed[] = new FailedCheck(self::text($status, 'context'), \is_string($status['target_url'] ?? null) ? $status['target_url'] : '', null),
                };
            }
        }

        return match (true) {
            0 === $total => new Checks(CheckState::None),
            $pending => new Checks(CheckState::Pending),
            [] !== $failed => new Checks(CheckState::Failed, $failed),
            default => new Checks(CheckState::Passed),
        };
    }

    /**
     * The full log of a failed check, as plain text, or null if there is none to read.
     */
    public function log(Repository $repository, FailedCheck $check): ?string
    {
        if (null === $check->actionsJob) {
            return null;
        }

        // Test tools print colours, and gh refuses to pass those on unless told to. An agent has no use for them.
        $log = $this->output($repository, ['api', '--allow-escape-sequences', \sprintf('repos/%s/actions/jobs/%d/logs', $repository->name, $check->actionsJob)]);

        return preg_replace('/\e(?:\[[0-?]*[ -\/]*[@-~]|\][^\a\e]*(?:\a|\e\\\\)|[@-Z\\\\-_])/', '', $log) ?? $log;
    }

    /**
     * Posts a review on a PR, once. The name marks it, so that a second call finds the first and does nothing.
     */
    public function postReview(Repository $repository, int $number, string $commit, string $name, string $text): void
    {
        self::requireCommit($commit);
        $path = \sprintf('repos/%s/pulls/%d/reviews', $repository->name, $number);
        $this->postOnce($repository, $path, $name, $text, ['api', '--method', 'POST', $path, '-f', 'event=COMMENT', '-f', 'commit_id='.$commit, '-F', 'body=@-']);
    }

    /**
     * Posts a comment on a PR, once, in the same way.
     */
    public function postComment(Repository $repository, int $number, string $name, string $text): void
    {
        $this->postOnce($repository, \sprintf('repos/%s/issues/%d/comments', $repository->name, $number), $name, $text, ['pr', 'comment', (string) $number, '--repo', $repository->name, '--body-file', '-']);
    }

    /**
     * @param list<string> $command The gh command that posts the text from its input
     */
    private function postOnce(Repository $repository, string $list, string $name, string $text, array $command): void
    {
        $mark = \sprintf('<!-- ticket-runner: %s -->', $name);
        foreach (self::rows($this->json($repository, ['api', '--paginate', '--slurp', $list.'?per_page=100'])) as $page) {
            foreach (self::rows($page) as $post) {
                if (str_contains(\is_string($post['body'] ?? null) ? $post['body'] : '', $mark)) {
                    return;
                }
            }
        }
        // An agent wrote this text. An @name in it must not notify a stranger.
        $text = preg_replace('/@(?=[A-Za-z0-9])/', "@\u{200B}", $text) ?? $text;
        if (mb_strlen($text) > self::MAX_POST) {
            $text = mb_substr($text, 0, self::MAX_POST)."\n\n[The rest was too long to post.]";
        }
        $this->output($repository, $command, $text."\n\n".$mark);
    }

    public function closeIssue(Repository $repository, int $number): void
    {
        $this->output($repository, ['issue', 'close', (string) $number, '--repo', $repository->name]);
    }

    /**
     * Merges only if the PR is still at the commit that passed its tests.
     *
     * The answer comes from looking at the PR afterwards and not from what gh printed. It is safe to call again.
     */
    public function merge(Repository $repository, int $number, string $commit): Merge
    {
        self::requireCommit($commit);
        $process = $this->run($repository, ['pr', 'merge', (string) $number, '--repo', $repository->name, '--squash', '--match-head-commit', $commit]);
        $message = trim($process->getErrorOutput());

        for ($try = 1; true; ++$try) {
            $pr = self::pullRequest($this->json($repository, ['pr', 'view', (string) $number, '--repo', $repository->name, '--json', 'number,state,headRefOid,url,mergeable']));
            if (PullRequestState::Open !== $pr->state || $pr->commit !== $commit || null !== $pr->hasConflict || $try >= 5) {
                break;
            }
            $this->clock->sleep(2);
        }

        return new Merge(match (true) {
            PullRequestState::Merged === $pr->state => MergeResult::Merged,
            PullRequestState::Closed === $pr->state => MergeResult::Refused,
            $pr->commit !== $commit => MergeResult::HeadMoved,
            true === $pr->hasConflict => MergeResult::Conflict,
            default => MergeResult::Refused,
        }, $message);
    }

    /**
     * @param array<mixed> $row
     */
    private static function pullRequest(array $row): PullRequest
    {
        return new PullRequest(
            self::int($row, 'number'),
            PullRequestState::tryFrom(self::text($row, 'state')) ?? throw new GitHubException('GitHub returned a PR in an unknown state.'),
            self::text($row, 'headRefOid'),
            self::text($row, 'url'),
            match (self::text($row, 'mergeable')) {
                'CONFLICTING' => true,
                'MERGEABLE' => false,
                default => null,
            },
        );
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<mixed>
     */
    private function json(Repository $repository, array $arguments): array
    {
        $data = json_decode($this->output($repository, $arguments), true);

        return \is_array($data) ? $data : throw new GitHubException('GitHub returned something this app does not understand.');
    }

    /**
     * @param list<string> $arguments
     */
    private function output(Repository $repository, array $arguments, ?string $input = null): string
    {
        $process = $this->run($repository, $arguments, $input);
        if (!$process->isSuccessful()) {
            throw new GitHubException(trim($process->getErrorOutput()) ?: 'gh failed without saying why.');
        }

        return $process->getOutput();
    }

    /**
     * @param list<string> $arguments
     */
    private function run(Repository $repository, array $arguments, ?string $input = null): Process
    {
        // Tokens can expire within hours, so ask each time. It goes to gh in its environment and is never kept or shown.
        $token = $this->execute(['auth', 'token', '--user', $repository->account], ['GH_TOKEN' => false, 'GITHUB_TOKEN' => false]);
        if (!$token->isSuccessful() || '' === trim($token->getOutput())) {
            throw new GitHubException(\sprintf('The GitHub account "%s" is not signed in. Run: gh auth login', $repository->account));
        }

        return $this->execute($arguments, ['GH_TOKEN' => trim($token->getOutput()), 'GH_PROMPT_DISABLED' => '1'], $input);
    }

    /**
     * @param list<string>                $arguments
     * @param array<string, string|false> $environment
     */
    private function execute(array $arguments, array $environment, ?string $input = null): Process
    {
        $process = new Process([$this->command, ...$arguments], env: $environment, input: $input, timeout: self::TIME_LIMIT);
        try {
            $process->run();
        } catch (ProcessException $e) {
            throw new GitHubException($e->getMessage(), previous: $e);
        }

        return $process;
    }

    private static function requireCommit(string $commit): void
    {
        if (1 !== preg_match('/^[0-9a-f]{40}$/D', $commit)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a full commit SHA.', $commit));
        }
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : throw new GitHubException('GitHub left out something this app needs.');
    }

    /**
     * @return list<array<mixed>>
     */
    private static function rows(mixed $value): array
    {
        return array_values(array_map(self::map(...), self::map($value)));
    }

    /**
     * @param array<mixed> $row
     */
    private static function text(array $row, string $name): string
    {
        return \is_string($row[$name] ?? null) ? $row[$name] : throw new GitHubException(\sprintf('GitHub left out "%s".', $name));
    }

    /**
     * @param array<mixed> $row
     */
    private static function int(array $row, string $name): int
    {
        return \is_int($row[$name] ?? null) ? $row[$name] : throw new GitHubException(\sprintf('GitHub left out "%s".', $name));
    }
}
