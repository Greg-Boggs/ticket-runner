<?php

declare(strict_types=1);

namespace App\Git;

use Symfony\Component\Process\Process;

/**
 * The few things the app does itself in the project's folder. It never touches the files that are checked out there.
 */
final readonly class Git
{
    /**
     * Fetches a branch and returns the commit it is at on the server.
     */
    public function latest(string $folder, string $branch): string
    {
        $remote = 'refs/remotes/origin/'.$branch;
        $this->run($folder, ['fetch', '--quiet', 'origin', \sprintf('+refs/heads/%s:%s', $branch, $remote)]);

        return trim($this->run($folder, ['rev-parse', '--verify', $remote.'^{commit}']));
    }

    /**
     * The files that a branch changed since it left another one. A file that was moved counts under both names.
     *
     * @return list<string>
     */
    public function changed(string $folder, string $from, string $to): array
    {
        return array_values(array_filter(explode("\0", $this->run($folder, ['diff', '--name-only', '--no-renames', '-z', $from.'...'.$to])), static fn (string $file): bool => '' !== $file));
    }

    /**
     * The files in the folder with one of these endings, also new ones, but not those that Git ignores. A deleted file can
     * still be in the list.
     *
     * @param list<string> $endings
     *
     * @return list<string> paths from the folder
     */
    public function files(string $folder, array $endings): array
    {
        $patterns = array_map(static fn (string $ending): string => ':(icase)*.'.$ending, $endings);
        $files = explode("\0", $this->run($folder, ['ls-files', '--cached', '--others', '--exclude-standard', '-z', '--', ...$patterns]));

        // During a merge, Git lists a file with a conflict more than once.
        return array_values(array_unique(array_filter($files, static fn (string $file): bool => '' !== $file)));
    }

    /**
     * The address that the folder pushes to.
     */
    public function origin(string $folder): string
    {
        return trim($this->run($folder, ['remote', 'get-url', '--push', 'origin']));
    }

    /**
     * @return array<string, string|null> the branch in each worktree, by path
     */
    public function worktrees(string $folder): array
    {
        $worktrees = [];
        foreach (explode("\0\0", $this->run($folder, ['worktree', 'list', '--porcelain', '-z'])) as $entry) {
            if (1 === preg_match('/^worktree ([^\0]+)/', $entry, $path)) {
                $worktrees[$path[1]] = 1 === preg_match('/\0branch refs\/heads\/([^\0]+)/', $entry, $branch) ? $branch[1] : null;
            }
        }

        return $worktrees;
    }

    /**
     * Without --force, Git refuses if there are changed or new files in it.
     */
    public function removeWorktree(string $folder, string $path): void
    {
        $this->run($folder, ['worktree', 'remove', $path]);
    }

    /**
     * @param list<string> $arguments
     */
    private function run(string $folder, array $arguments): string
    {
        $process = new Process(['git', '-C', $folder, ...$arguments], env: ['GIT_TERMINAL_PROMPT' => '0'], timeout: 300);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new GitException(trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }
}
