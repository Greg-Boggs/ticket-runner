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
