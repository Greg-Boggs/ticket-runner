<?php

declare(strict_types=1);

namespace App\GitHub;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The only class that runs the gh command.
 *
 * Every method throws GitHubException when GitHub cannot be asked, so a failure is never mistaken for an answer.
 */
final readonly class GitHub
{
    private const int TIME_LIMIT = 60;

    /** The label that makes an issue an epic. */
    public const string EPIC = 'epic';

    /** GitHub allows 65,536 characters. */
    private const int MAX_POST = 60_000;

    /** Conclusions that let a PR through, as GitHub itself treats them. */
    private const array PASSING = ['success', 'neutral', 'skipped'];

    private const string EPICS = <<<'GRAPHQL'
        query($owner: String!, $name: String!, $endCursor: String) {
          repository(owner: $owner, name: $name) {
            nameWithOwner
            issues(first: 50, after: $endCursor, labels: ["epic"], states: [OPEN], orderBy: {field: CREATED_AT, direction: ASC}) {
              pageInfo { hasNextPage endCursor }
              nodes {
                number title
                subIssues(first: 100) {
                  totalCount
                  nodes {
                    number title state
                    author { login }
                    repository { nameWithOwner }
                    labels(first: 20) { nodes { name } }
                    blockedBy(first: 50) { totalCount nodes { number state repository { nameWithOwner } } }
                  }
                }
              }
            }
          }
        }
        GRAPHQL;

    public function __construct(
        #[Autowire('%env(GH_COMMAND)%')]
        private string $command,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Null means that there is no such command.
     */
    public function version(): ?string
    {
        $process = $this->execute(['--version'], []);
        if (127 === $process->getExitCode() && !is_file($this->command) && null === new ExecutableFinder()->find($this->command)) {
            return null;
        }
        if (!$process->isSuccessful() || 1 !== preg_match('/\d+\.\d+\.\d+/', $process->getOutput(), $version)) {
            throw new GitHubException(trim($process->getErrorOutput()) ?: 'The gh command does not say its version.');
        }

        return $version[0];
    }

    /**
     * The accounts that gh is signed in to, the active one first.
     *
     * @return list<string>
     */
    public function accounts(): array
    {
        $process = $this->execute(['auth', 'status', '--json', 'hosts'], ['GH_TOKEN' => false, 'GITHUB_TOKEN' => false]);
        $data = json_decode($process->getOutput(), true);
        if (!$process->isSuccessful() || !\is_array($data)) {
            throw new GitHubException(trim($process->getErrorOutput()) ?: 'gh did not say which accounts it is signed in to.');
        }
        $accounts = [];
        $error = null;
        foreach (self::rows(self::map($data['hosts'] ?? null)['github.com'] ?? []) as $row) {
            if ('success' === ($row['state'] ?? null)) {
                $accounts[self::text($row, 'login')] = true === ($row['active'] ?? null);
            } elseif (\is_string($row['error'] ?? null) && !str_contains($row['error'], '401')) {
                // GitHub did not turn the sign-in down, so this says nothing about the account.
                $error = $row['error'];
            }
        }
        if ([] === $accounts && null !== $error) {
            throw new GitHubException('GitHub cannot be reached. '.$error);
        }
        arsort($accounts);

        return array_map(strval(...), array_keys($accounts));
    }

    public function access(Repository $repository): Access
    {
        $data = $this->json($repository, ['repo', 'view', $repository->name, '--json', 'nameWithOwner,viewerPermission']);

        return new Access(
            new Repository(self::text($data, 'nameWithOwner'), $repository->account),
            \in_array(self::text($data, 'viewerPermission'), ['ADMIN', 'MAINTAIN', 'WRITE'], true),
        );
    }

    /**
     * The open issues with the label "epic", each with its open sub-issues.
     *
     * @return list<Epic>
     */
    public function epics(Repository $repository): array
    {
        [$owner, $name] = explode('/', $repository->name);
        $epics = [];
        foreach (self::rows($this->json($repository, ['api', 'graphql', '--paginate', '--slurp', '-f', 'owner='.$owner, '-f', 'name='.$name, '-f', 'query='.self::EPICS])) as $page) {
            $found = self::map(self::map($page['data'] ?? null)['repository'] ?? null);
            foreach (self::rows(self::map($found['issues'] ?? null)['nodes'] ?? null) as $epic) {
                $number = self::int($epic, 'number');
                $tickets = [];
                $subIssues = self::map($epic['subIssues'] ?? null);
                $nodes = array_filter(self::map($subIssues['nodes'] ?? null));
                if (self::int($subIssues, 'totalCount') !== \count($nodes)) {
                    throw new GitHubException(\sprintf('GitHub did not list every sub-issue of #%d.', $number));
                }
                foreach (self::rows($nodes) as $ticket) {
                    $labels = array_column(self::rows(self::map($ticket['labels'] ?? null)['nodes'] ?? null), 'name');
                    // A sub-issue can live in another repository, where this project has no folder to work in.
                    if ('OPEN' === self::text($ticket, 'state') && !\in_array(self::EPIC, $labels, true) && self::home($ticket) === self::text($found, 'nameWithOwner')) {
                        $tickets[] = new SubIssue(
                            self::int($ticket, 'number'),
                            self::text($ticket, 'title'),
                            \is_array($ticket['author'] ?? null) ? self::text($ticket['author'], 'login') : null,
                            self::openBlockers($ticket),
                        );
                    }
                }
                $epics[] = new Epic($number, self::text($epic, 'title'), $tickets, 0 === self::int($subIssues, 'totalCount'));
            }
        }

        return $epics;
    }

    /**
     * Every open issue that is not an epic, the newest first. Unlike in epics(), it does not need to belong to one.
     *
     * @return list<ListedTicket>
     */
    public function tickets(Repository $repository): array
    {
        $tickets = [];
        // Without a limit, gh stops at 30.
        foreach (self::rows($this->json($repository, ['issue', 'list', '--repo', $repository->name, '--state', 'open', '--limit', '100000', '--json', 'number,title,labels,issueType'])) as $issue) {
            $type = self::map($issue['issueType'] ?? []);
            $typeName = $type['name'] ?? null;
            if (!\in_array(self::EPIC, array_column(self::rows($issue['labels'] ?? null), 'name'), true) && (!\is_string($typeName) || 'epic' !== strtolower($typeName))) {
                $tickets[] = new ListedTicket(self::int($issue, 'number'), self::text($issue, 'title'));
            }
        }

        return $tickets;
    }

    /**
     * @param array<mixed> $ticket
     *
     * @return list<string>
     */
    private static function openBlockers(array $ticket): array
    {
        $blockedBy = self::map($ticket['blockedBy'] ?? null);
        // GitHub leaves out issues that the account may not see.
        $nodes = array_filter(self::map($blockedBy['nodes'] ?? null));
        $open = [];
        foreach (self::rows($nodes) as $blocker) {
            if ('CLOSED' !== self::text($blocker, 'state')) {
                $open[] = (self::home($blocker) === self::home($ticket) ? '' : self::home($blocker)).'#'.self::int($blocker, 'number');
            }
        }
        if (self::int($blockedBy, 'totalCount') > \count($nodes)) {
            $open[] = 'an issue that GitHub did not show';
        }

        return $open;
    }

    /**
     * Here GitHub names the repository only in the address.
     *
     * @param array<mixed> $issue
     */
    private static function reference(Repository $from, array $issue): string
    {
        if (1 !== preg_match('~^https://github\.com/([^/]+/[^/]+)/~', self::text($issue, 'url'), $address)) {
            throw new GitHubException('GitHub gave an issue an address this app does not understand.');
        }

        return (0 === strcasecmp($address[1], $from->name) ? '' : $address[1]).'#'.self::int($issue, 'number');
    }

    /**
     * @param array<mixed> $issue
     */
    private static function home(array $issue): string
    {
        return self::text(self::map($issue['repository'] ?? null), 'nameWithOwner');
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
            array_values(array_map(static fn (array $blocker): string => self::reference($repository, $blocker), $open)),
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

    /**
     * GitHub creates the label if the repository does not have it.
     */
    public function addLabel(Repository $repository, int $issue, string $label): void
    {
        $this->output($repository, ['api', '--method', 'POST', \sprintf('repos/%s/issues/%d/labels', $repository->name, $issue), '-f', 'labels[]='.$label]);
    }

    public function removeLabel(Repository $repository, int $issue, string $label): void
    {
        $process = $this->run($repository, ['api', '--method', 'DELETE', \sprintf('repos/%s/issues/%d/labels/%s', $repository->name, $issue, rawurlencode($label))]);
        // Someone may have taken it off already.
        if (!$process->isSuccessful() && !str_contains($process->getErrorOutput(), 'Label does not exist')) {
            throw new GitHubException(trim($process->getErrorOutput()) ?: 'gh failed without saying why.');
        }
    }

    /**
     * Creates an issue, once. The mark goes into its text, so that a second call finds the first issue.
     *
     * @param list<int> $blockers the issues that have to be closed first
     *
     * @return int its number
     */
    public function createIssue(Repository $repository, string $title, string $text, string $mark, ?int $parent, array $blockers = []): int
    {
        $mark = \sprintf('<!-- ticket-runner: %s -->', $mark);
        foreach (self::rows($this->json($repository, ['issue', 'list', '--repo', $repository->name, '--state', 'all', '--limit', '100', '--json', 'number,body'])) as $issue) {
            if (str_contains(\is_string($issue['body'] ?? null) ? $issue['body'] : '', $mark)) {
                $number = self::int($issue, 'number');
                if (null === $parent && [] === $blockers) {
                    return $number;
                }
                // gh adds these after it has made the issue, so they may be missing.
                $there = $this->issue($repository, $number);
                $missing = array_values(array_filter($blockers, static fn (int $blocker): bool => !\in_array('#'.$blocker, $there->openBlockers, true)));
                $changes = [
                    ...(null === $parent || $parent === $there->parent ? [] : ['--parent', (string) $parent]),
                    ...([] === $missing ? [] : ['--add-blocked-by', implode(',', $missing)]),
                ];
                if ([] !== $changes) {
                    $this->output($repository, ['issue', 'edit', (string) $number, '--repo', $repository->name, ...$changes]);
                }

                return $number;
            }
        }
        $address = $this->output(
            $repository,
            ['issue', 'create', '--repo', $repository->name, '--title', $title, '--body-file', '-', ...(null === $parent ? [] : ['--parent', (string) $parent]), ...([] === $blockers ? [] : ['--blocked-by', implode(',', $blockers)])],
            $text."\n\n".$mark,
        );

        return 1 === preg_match('~/issues/(\d+)\s*$~', $address, $number) ? (int) $number[1] : throw new GitHubException('GitHub did not say which issue it made.');
    }

    public function closeIssue(Repository $repository, int $number): void
    {
        $this->output($repository, ['issue', 'close', (string) $number, '--repo', $repository->name]);
    }

    /**
     * Closes an epic, unless one of its sub-issues is still open. Those can be issues that the app knows nothing about.
     *
     * @return bool whether it is closed now
     */
    public function closeEpic(Repository $repository, int $number): bool
    {
        $epic = $this->json($repository, ['issue', 'view', (string) $number, '--repo', $repository->name, '--json', 'state,subIssues']);
        if ('OPEN' !== self::text($epic, 'state')) {
            return true;
        }
        $subIssues = self::map($epic['subIssues'] ?? null);
        $nodes = self::rows($subIssues['nodes'] ?? null);
        // If GitHub does not list all of them, one of the others may be open.
        if (self::int($subIssues, 'totalCount') !== \count($nodes) || array_any($nodes, static fn (array $issue): bool => 'CLOSED' !== self::text($issue, 'state'))) {
            return false;
        }
        $this->closeIssue($repository, $number);

        return true;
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
