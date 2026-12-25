<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\Git;
use App\Git\GitException;
use App\Storage\JobStore;
use App\T3\T3;
use App\T3\T3Exception;

/**
 * Removes the worktrees that the app had made for a ticket. When in doubt, it leaves them.
 */
final readonly class Worktrees
{
    public function __construct(private JobStore $jobs, private T3 $t3, private Git $git)
    {
    }

    /**
     * The branches stay, so commits that were never pushed are not lost.
     *
     * @return list<string> why a worktree was left, one line for each
     */
    public function remove(Ticket $ticket): array
    {
        $left = [];
        // Only threads that the app started are in its jobs.
        foreach (array_unique(array_filter(array_column($this->jobs->forTicket($ticket->id), 'thread'), is_string(...))) as $id) {
            try {
                $thread = $this->t3->show($id);
                $branch = null === $thread->worktree ? null : $this->git->worktrees($ticket->folder)[$thread->worktree] ?? null;
                if (null === $thread->worktree || null === $branch) {
                    // It is gone already.
                    continue;
                }
                if ($branch !== $thread->branch || !$ticket->owns($branch)) {
                    $left[] = \sprintf('Left the worktree %s, because it is on the branch "%s".', $thread->worktree, $branch);
                } elseif ($thread->status->isWorking()) {
                    $left[] = \sprintf('Left the worktree %s, because its thread is still busy.', $thread->worktree);
                } else {
                    $this->git->removeWorktree($ticket->folder, $thread->worktree);
                }
            } catch (GitException|T3Exception $e) {
                $left[] = \sprintf('Left the worktree of thread %s: %s', $id, $e->getMessage());
            }
        }

        return $left;
    }
}
