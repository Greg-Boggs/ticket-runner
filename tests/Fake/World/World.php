<?php

declare(strict_types=1);

/**
 * A small T3 and GitHub that remember what happened, for tests that stop the app and start it again.
 *
 * The agents really commit and push. State lives in world.json in the folder named by FAKE_WORLD, next to the "server"
 * repository. If FAKE_WORLD_KILL is set, the first time each command is run it kills the app before doing anything, and
 * the second time it kills the app after doing it.
 */
final class World
{
    private string $folder;

    /** @var array<string, mixed> */
    private array $state;

    public function __construct()
    {
        $this->folder = (string) getenv('FAKE_WORLD');
        $this->state = json_decode((string) file_get_contents($this->folder.'/world.json'), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $arguments
     */
    public function t3(array $arguments): void
    {
        [, $verb, $target] = $arguments;
        $option = static fn (string $name): string => $arguments[(int) array_search($name, $arguments, true) + 1];
        // The file with the format and the job number are different each time.
        $key = (string) preg_replace('/\S*ticket-runner-\S+|job \d+/', '', implode(' ', $arguments));
        $prompt = in_array('-', $arguments, true) ? (string) stream_get_contents(\STDIN) : '';
        $this->killBefore($key.$prompt);

        switch ($verb) {
            case 'start':
                $branch = $option('--branch');
                if (in_array($branch, array_column($this->state['threads'], 'branch'), true)) {
                    fwrite(\STDERR, 'Branch already exists. No thread was created.');
                    exit(1);
                }
                $target = 'mcp:'.(count($this->state['threads']) + 1);
                $worktree = $this->folder.'/worktree-'.str_replace('/', '-', $branch);
                $this->git('shop', 'worktree', 'add', '-q', '-b', $branch, $worktree, $option('--worktree'));
                $this->state['threads'][$target] = ['threadId' => $target, 'title' => $option('--title'), 'branch' => $branch, 'worktreePath' => $worktree, 'runCount' => 0];
                // no break
            case 'send':
                $this->say($target, $prompt);
                // The real command lives on without the app while its agent works.
                $this->killAfter($key.$prompt, true);
                $this->finish($target);
                $this->print($this->reply($target));
                break;
            case 'show':
                // An agent that lost its audience is still busy the first time, and done the next.
                $thread = $this->state['threads'][$target];
                if ('running' === $thread['status'] && ($thread['seen'] ?? false)) {
                    $this->finish($target);
                } else {
                    $this->state['threads'][$target]['seen'] = true;
                }
                $this->save();
                $this->print(['thread' => $thread]);
                break;
            case 'list':
                $this->print(array_values($this->state['threads']));
                break;
            case 'configure':
                $this->killAfter($key);
                $this->print(['ok' => true]);
        }
    }

    /**
     * @param list<string> $arguments
     */
    public function gh(array $arguments): void
    {
        $command = implode(' ', array_slice($arguments, 0, 2));
        if ('auth token' === $command) {
            echo "token\n";

            return;
        }
        $key = implode(' ', $arguments);
        $input = [] !== array_intersect(['--body-file', 'body=@-'], $arguments) ? (string) stream_get_contents(\STDIN) : '';
        $this->killBefore($key);

        $head = $this->git('server', 'rev-parse', '--verify', '-q', 'ticket/289');
        $pr = ['number' => 351, 'state' => $this->state['pr'], 'headRefOid' => $head, 'url' => 'https://pr', 'mergeable' => $this->state['conflict'] ? 'CONFLICTING' : 'MERGEABLE', 'isCrossRepository' => false];
        $answer = null;
        if ('issue view' === $command) {
            $answer = ['number' => 289, 'title' => 'Retry failed payments', 'body' => 'Payments fail.', 'state' => $this->state['issue'], 'labels' => [], 'parent' => null, 'blockedBy' => ['totalCount' => 0, 'nodes' => []]];
        } elseif ('issue close' === $command) {
            $this->state['issue'] = 'CLOSED';
            $this->did('close');
        } elseif ('repo view' === $command) {
            $answer = ['defaultBranchRef' => ['name' => 'main'], 'nameWithOwner' => 'example/shop', 'viewerPermission' => 'WRITE'];
        } elseif ('pr list' === $command) {
            $answer = null === $this->state['pr'] ? [] : [$pr];
        } elseif ('pr view' === $command) {
            $answer = $pr;
        } elseif ('pr merge' === $command) {
            if ('OPEN' !== $this->state['pr'] || $this->state['conflict'] || $arguments[(int) array_search('--match-head-commit', $arguments, true) + 1] !== $head) {
                fwrite(\STDERR, 'The PR is not mergeable.');
                exit(1);
            }
            $this->state['pr'] = 'MERGED';
            $this->did('merge');
        } elseif ('pr comment' === $command || str_contains($key, '--method POST')) {
            $this->state['posts'][] = ['body' => $input];
            $this->did('pr comment' === $command ? 'comment' : 'review');
        } elseif (str_contains($key, '/check-runs')) {
            $failed = 1 === preg_match('/[0-9a-f]{40}/', $key, $commit) && $commit[0] === $this->state['broken'];
            $answer = [['check_runs' => [['id' => 5, 'name' => 'test', 'status' => 'completed', 'conclusion' => $failed ? 'failure' : 'success', 'html_url' => 'https://run', 'app' => ['slug' => 'github-actions']]]]];
        } elseif (str_contains($key, '/status?')) {
            $answer = [['statuses' => []]];
        } elseif (str_contains($key, '/logs')) {
            $answer = 'It broke here.';
        } elseif (str_contains($key, '/reviews?') || str_contains($key, '/comments?')) {
            $answer = [$this->state['posts']];
        } else {
            throw new LogicException('Unknown gh command: '.$key);
        }
        $this->killAfter($key);
        $this->print($answer);
    }

    private function say(string $id, string $prompt): void
    {
        $thread = &$this->state['threads'][$id];
        if ('running' === ($thread['status'] ?? null)) {
            throw new LogicException('A message was sent to a thread that was still working.');
        }
        $thread['job'] = match (true) {
            str_contains($prompt, 'Do GitHub issue') => 'build',
            str_contains($prompt, 'The tests failed') => 'fix_tests',
            str_contains($prompt, 'Review PR') => 'reviewing',
            str_contains($prompt, 'Another agent reviewed') => 'fix_review',
            str_contains($prompt, 'cannot merge') => 'fix_conflict',
            str_contains($prompt, 'Submit that result again') => 'submit_again',
            default => throw new LogicException('Unknown prompt: '.$prompt),
        };
        $this->did($thread['job']);
        $thread['status'] = 'running';
        $thread['seen'] = false;
        ++$thread['runCount'];
        $this->save();
    }

    private function finish(string $id): void
    {
        $thread = &$this->state['threads'][$id];
        $job = $thread['job'];
        if (in_array($job, ['build', 'fix_tests', 'fix_review', 'fix_conflict'], true)) {
            $folder = basename($thread['worktreePath']);
            $this->git($folder, '-c', 'user.name=A', '-c', 'user.email=a@example.com', 'commit', '-q', '--allow-empty', '-m', $job);
            $this->git($folder, 'push', '-q', 'origin', $thread['branch']);
        }
        if ('build' === $job) {
            $this->state['pr'] = 'OPEN';
            $this->state['broken'] = $this->git('server', 'rev-parse', $thread['branch']);
        }
        if ('fix_conflict' === $job) {
            $this->state['conflict'] = false;
        }
        $thread['output'] = match ($job) {
            'build' => ['pr' => 351, 'summary' => 'Did it.', 'try' => '', 'undone' => ''],
            'fix_tests' => ['outcome' => 'fixed', 'reason' => 'A typo.'],
            'reviewing' => ['findings' => [['severity' => 'high', 'file' => 'a.php', 'problem' => 'It breaks.']]],
            'fix_review' => ['answers' => [['finding' => 1, 'fixed' => true, 'reason' => 'Fixed it.']]],
            'fix_conflict' => ['reason' => 'Kept both.'],
            'submit_again' => $thread['output'],
        };
        $thread['status'] = 'completed';
        $this->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function reply(string $id): array
    {
        return ['threadId' => $id, 'status' => 'completed', 'reply' => 'Done.', 'error' => null, 'output' => $this->state['threads'][$id]['output']];
    }

    private function did(string $what): void
    {
        $this->state['did'][$what] = ($this->state['did'][$what] ?? 0) + 1;
        $this->save();
    }

    private function killBefore(string $key): void
    {
        $this->killOnce('before '.$key);
    }

    private function killAfter(string $key, bool $outlive = false): void
    {
        $this->killOnce('after '.$key, $outlive);
    }

    private function killOnce(string $moment, bool $outlive = false): void
    {
        $moment = md5($moment);
        if (false === getenv('FAKE_WORLD_KILL') || in_array($moment, $this->state['killed'], true)) {
            return;
        }
        $this->state['killed'][] = $moment;
        $this->save();
        posix_kill(posix_getppid(), \SIGKILL);
        if ($outlive) {
            sleep(1);
        }
        exit(1);
    }

    private function git(string $folder, string ...$arguments): string
    {
        exec(implode(' ', array_map(escapeshellarg(...), ['git', '-C', $this->folder.'/'.$folder, ...$arguments])).' 2>&1', $output);

        return implode("\n", $output);
    }

    private function save(): void
    {
        file_put_contents($this->folder.'/world.json', json_encode($this->state, \JSON_THROW_ON_ERROR));
    }

    private function print(mixed $answer): void
    {
        echo is_string($answer) ? $answer : json_encode($answer, \JSON_THROW_ON_ERROR);
    }
}
