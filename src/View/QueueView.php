<?php

declare(strict_types=1);

namespace App\View;

use App\Runner\AgentStep;
use App\Runner\RunnerLock;
use App\Storage\GoStore;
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
        private GoStore $go,
    ) {
    }

    /**
     * @return array{epics: list<array{number: int, index: int, title: string, tickets: list<array<string, mixed>>, done: int, complete: bool}>, isAlive: bool, isRunning: bool, now: string}
     */
    public function of(int $projectId): array
    {
        $rows = $this->projects->tickets($projectId);
        $jobs = $this->jobs->latest($projectId);
        $isAlive = $this->lock->isHeld();
        $isRunning = $isAlive && $this->go->get($projectId)->busy;
        $done = [];
        foreach ($rows as $row) {
            if (TicketState::Done->value === $row['state']) {
                $done[] = '#'.$row['number'];
            }
        }

        // The order of the queue: the docs, the epics, and then what has no epic.
        $epics = [];
        if ('docs' === ($rows[0]['kind'] ?? null)) {
            $epics['docs'] = self::epic(0, $this->projects->startAt($projectId)->part());
        }
        $titles = $this->projects->plannedEpics($projectId);
        foreach ($rows as $row) {
            if (0 !== (int) $row['epic_number']) {
                $titles[(int) $row['epic_number']] = (string) $row['epic_title'] ?: '#'.$row['epic_number'];
            }
        }
        ksort($titles);
        foreach ($titles as $number => $title) {
            $epics[$number] = self::epic($number, $title, \count($epics) + (isset($epics['docs']) ? 0 : 1));
        }
        $now = '';
        $current = null;
        foreach ($rows as $row) {
            $state = TicketState::from((string) $row['state']);
            $ticket = $this->ticket($row, $state, $jobs[(int) $row['id']] ?? null, $isRunning, $done);
            if (\in_array($ticket['tag'], ['running', 'stopped'], true)) {
                // The runner works on one ticket at a time, and takes the first that has started. The others wait for it.
                if (null === $current) {
                    $current = $ticket['number'];
                } else {
                    $ticket['tag'] = 'queued';
                    $ticket['about'] = \sprintf('Carries on after #%d', $current);
                    $ticket['limited'] = false;
                }
            }
            $number = 'docs' === $row['kind'] ? 'docs' : (int) $row['epic_number'];
            $epics[$number] ??= self::epic(0, 'No epic');
            $epics[$number]['tickets'][] = $ticket;
            $epics[$number]['done'] += TicketState::Done === $state ? 1 : 0;
            // A stuck ticket never counts as complete. You have to decide on it first.
            $epics[$number]['complete'] = $epics[$number]['complete'] && 'running' !== $ticket['tag'] && 'stopped' !== $ticket['tag'] && $state->isOver();
            if (\in_array($ticket['tag'], ['running', 'stopped'], true) || ('' === $now && TicketState::ReadyForYou === $state)) {
                $now = \sprintf('#%d: %s', $ticket['number'], $ticket['about']);
            }
        }

        foreach ($epics as &$epic) {
            $epic['tickets'] = self::withMoves($epic['tickets']);
            $epic['complete'] = $epic['complete'] && [] !== $epic['tickets'];
        }
        unset($epic);

        return [
            'epics' => array_values($epics),
            'isAlive' => $isAlive,
            'isRunning' => $isRunning,
            'now' => '' === $now ? \sprintf('%d of %d tickets done', \count($done), \count($rows)) : $now,
        ];
    }

    /**
     * @return array{number: int, index: int, title: string, tickets: list<array<string, mixed>>, done: int, complete: bool}
     */
    private static function epic(int $number, string $title, int $index = 0): array
    {
        return ['number' => $number, 'index' => $index, 'title' => $title, 'tickets' => [], 'done' => 0, 'complete' => true];
    }

    /**
     * Says for each waiting ticket which one it would go in front of if you moved it one place. 0 is the end, null is no move.
     *
     * @param list<array<string, mixed>> $tickets
     *
     * @return list<array<string, mixed>>
     */
    private static function withMoves(array $tickets): array
    {
        $waiting = array_keys(array_filter($tickets, static fn (array $ticket): bool => TicketState::Waiting->value === $ticket['tag']));
        foreach ($waiting as $at => $key) {
            if (\count($waiting) > 1) {
                $tickets[$key]['move'] = [
                    'up' => 0 === $at ? null : $tickets[$waiting[$at - 1]]['number'],
                    'down' => !isset($waiting[$at + 1]) ? null : (isset($waiting[$at + 2]) ? $tickets[$waiting[$at + 2]]['number'] : 0),
                ];
            }
        }

        return $tickets;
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
        // The first ticket is done by then, and stands for the project.
        $step = null === $job || null !== $job['ended_at'] ? null : AgentStep::from((string) $job['step']);
        $isPlanning = \in_array($step, [AgentStep::Epics, AgentStep::Tickets, AgentStep::Report], true);
        $rules = new TicketRules(stopAtEachPr: true);
        $try = null === $view ? '' : ', try '.$view->attempt;

        return [
            'number' => (int) $row['number'],
            'title' => (string) $row['title'],
            'tag' => match (true) {
                $isPlanning => $isRunning ? 'running' : 'stopped',
                TicketState::ReadyForYou === $state => 'yours',
                \in_array($state, [TicketState::Waiting, TicketState::Stuck, TicketState::Done, TicketState::Skipped], true) => $state->value,
                default => $isRunning ? 'running' : 'stopped',
            },
            'about' => $isPlanning ? (AgentStep::Report === $step ? 'Writing' : 'Creating').' the '.$view->step.$try : ucfirst(match ($state) {
                TicketState::Waiting => [] === $blockers ? '' : 'blocked by '.implode(', ', $blockers),
                TicketState::Building, TicketState::Reviewing, TicketState::FixingReview => JobView::words($state->value).$try,
                TicketState::FixingTests => \sprintf('fixing tests, try %d of %d', $row['test_fixes'], $rules->maxTestFixes),
                TicketState::FixingConflict => \sprintf('fixing conflict, try %d of %d', $row['conflict_fixes'], $rules->maxConflictFixes),
                TicketState::Testing, TicketState::Merging => JobView::words($state->value),
                TicketState::ReadyForYou => 'ready for your review',
                TicketState::Stuck => JobView::words((string) $row['stuck_reason']),
                TicketState::Done, TicketState::Skipped => '',
            }),
            'limited' => ($isPlanning || $state->needsRunner()) && true === $view?->isLimited,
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
