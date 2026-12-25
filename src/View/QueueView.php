<?php

declare(strict_types=1);

namespace App\View;

use App\Runner\RunnerLock;
use App\Runner\StuckInARow;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\Ticket\TicketRules;
use App\Ticket\TicketState;

/**
 * A project's tickets as the queue screen shows them.
 *
 * It only reads what the app has saved. The screen asks every 2 seconds, which is too often to ask GitHub.
 */
final readonly class QueueView
{
    public function __construct(
        private ProjectStore $projects,
        private TicketStore $tickets,
        private JobStore $jobs,
        private RunnerLock $lock,
    ) {
    }

    /**
     * @return array{epics: list<array{number: int, title: string, tickets: list<array<string, mixed>>, done: int, complete: bool}>, isRunning: bool, isFinished: bool, undecided: list<int>, now: string}
     */
    public function of(int $projectId): array
    {
        $rows = $this->projects->tickets($projectId);
        $jobs = $this->jobs->latest($projectId);
        $isRunning = $this->lock->isHeld();
        $done = [];
        foreach ($rows as $row) {
            if (TicketState::Done->value === $row['state']) {
                $done[] = '#'.$row['number'];
            }
        }

        $epics = [];
        $now = '';
        $finished = 0;
        foreach ($rows as $row) {
            $state = TicketState::from((string) $row['state']);
            $ticket = $this->ticket($row, $state, $jobs[(int) $row['id']] ?? null, $isRunning, $done);
            $number = (int) $row['epic_number'];
            $epics[$number] ??= ['number' => $number, 'title' => 0 === $number ? 'No epic' : ((string) $row['epic_title'] ?: '#'.$number), 'tickets' => [], 'done' => 0, 'complete' => true];
            $epics[$number]['tickets'][] = $ticket;
            $epics[$number]['done'] += TicketState::Done === $state ? 1 : 0;
            // A stuck ticket never counts as complete. You have to decide on it first.
            $isOver = TicketState::Done === $state || TicketState::Skipped === $state;
            $epics[$number]['complete'] = $epics[$number]['complete'] && $isOver;
            $finished += $isOver ? 1 : 0;
            if ($state->needsRunner() || ('' === $now && TicketState::ReadyForYou === $state)) {
                $now = \sprintf('#%d: %s', $ticket['number'], $ticket['about']);
            }
        }

        return [
            'epics' => array_values($epics),
            'isRunning' => $isRunning,
            'isFinished' => $finished === \count($rows),
            'undecided' => StuckInARow::find($this->tickets->projectHistory($projectId)),
            'now' => '' === $now ? \sprintf('%d of %d tickets done', \count($done), \count($rows)) : $now,
        ];
    }

    /**
     * @param array<string, scalar|null>      $row
     * @param array<string, scalar|null>|null $job
     * @param list<string>                    $done
     *
     * @return array{number: int, title: string, tag: string, about: string, limited: bool, limitResetsAt: ?\DateTimeImmutable, detail: string, prNumber: ?int, chat: ?int}
     */
    private function ticket(array $row, TicketState $state, ?array $job, bool $isRunning, array $done): array
    {
        $view = null === $job ? null : JobView::from($job);
        $blockers = [];
        foreach ((array) json_decode((string) $row['blocked_by'], true) as $blocker) {
            if (\is_string($blocker) && !\in_array($blocker, $done, true)) {
                $blockers[] = $blocker;
            }
        }
        $rules = new TicketRules(stopAtEachPr: true);
        $try = null === $view ? '' : ', try '.$view->attempt;

        return [
            'number' => (int) $row['number'],
            'title' => (string) $row['title'],
            'tag' => match ($state) {
                TicketState::ReadyForYou => 'yours',
                TicketState::Waiting, TicketState::Stuck, TicketState::Done, TicketState::Skipped => $state->value,
                default => $isRunning ? 'running' : 'stopped',
            },
            'about' => ucfirst(match ($state) {
                TicketState::Waiting => [] === $blockers ? '' : 'blocked by '.implode(', ', $blockers),
                TicketState::Building, TicketState::Reviewing, TicketState::FixingReview => JobView::words($state->value).$try,
                TicketState::FixingTests => \sprintf('fixing tests, try %d of %d', $row['test_fixes'], $rules->maxTestFixes),
                TicketState::FixingConflict => \sprintf('fixing conflict, try %d of %d', $row['conflict_fixes'], $rules->maxConflictFixes),
                TicketState::Testing, TicketState::Merging => JobView::words($state->value),
                TicketState::ReadyForYou => 'ready for your review',
                TicketState::Stuck => JobView::words((string) $row['stuck_reason']),
                TicketState::Done, TicketState::Skipped => '',
            }),
            'limited' => $state->needsRunner() && true === $view?->isLimited,
            'limitResetsAt' => $view?->limitResetsAt,
            'detail' => TicketState::Stuck === $state ? $this->lastDetail((int) $row['id']) : '',
            'prNumber' => null === $row['pr_number'] ? null : (int) $row['pr_number'],
            'chat' => true === $view?->hasChat ? $view->id : null,
        ];
    }

    /**
     * The whole text is on the ticket's own page.
     */
    private function lastDetail(int $ticket): string
    {
        $history = $this->tickets->history($ticket);

        return mb_strimwidth((string) (end($history)['detail'] ?? ''), 0, 300, '…');
    }
}
