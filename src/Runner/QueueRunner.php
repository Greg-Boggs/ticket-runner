<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Go\Orders;
use App\Go\StopAt;
use App\Storage\GoStore;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\Ticket\TicketState;
use Symfony\Component\Clock\ClockInterface;

/**
 * Works through a project's tickets one at a time, epic by epic, and skips a ticket until its blockers are closed.
 *
 * If it is to stop at the end of an epic, it starts nothing outside that epic.
 */
final readonly class QueueRunner
{
    /** GitHub can take a moment to notice that a blocker was just closed. */
    private const int TRIES = 5;

    public function __construct(
        private ProjectStore $projects,
        private TicketStore $tickets,
        private TicketRunner $runner,
        private StuckTickets $stuck,
        private GitHub $gitHub,
        private GoStore $go,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param callable(Ticket): void $onChange called after every saved change
     */
    public function run(int $projectId, callable $onChange, Orders $orders): QueueEnd
    {
        while (true) {
            if (!$orders->mayGoOn()) {
                return new QueueEnd(QueueEndReason::Paused);
            }
            try {
                $this->stuck->label($projectId);
            } catch (GitHubException) {
                // A label is no reason to stop. It is tried again after the next ticket.
            }
            $next = $this->next($projectId, $orders);
            if ($next instanceof QueueEnd) {
                return $next;
            }
            // A ticket that gets stuck is set aside, and the others carry on.
            $this->go->busy($projectId, true);
            try {
                $this->runner->run($next, $onChange, $orders, approved: StopAt::Pr !== $orders->stopAt());
            } finally {
                $this->go->busy($projectId, false);
            }
        }
    }

    /**
     * The id of the ticket to work on now, or why there is none.
     */
    private function next(int $projectId, Orders $orders): int|QueueEnd
    {
        $repository = $this->projects->repository($projectId);
        $rows = $this->projects->tickets($projectId);
        if ([] === $rows) {
            throw new CannotContinue('No tickets are chosen for this project.');
        }
        $states = [];
        foreach ($rows as $row) {
            $states[(int) $row['number']] = TicketState::from((string) $row['state']);
        }

        $undecided = StuckInARow::find($this->tickets->projectHistory($projectId));
        if ([] !== $undecided) {
            return new QueueEnd(QueueEndReason::TooManyStuck, problems: self::stuck($rows, $undecided));
        }

        // Finish what was started before starting anything else.
        foreach ($rows as $row) {
            if (TicketState::from((string) $row['state'])->needsRunner()) {
                return (int) $row['id'];
            }
        }
        foreach ($rows as $row) {
            if (TicketState::ReadyForYou->value === $row['state']) {
                return StopAt::Pr !== $orders->stopAt() ? (int) $row['id'] : new QueueEnd(QueueEndReason::ReadyForYou, $this->tickets->get((int) $row['id']));
            }
        }

        $epic = StopAt::Epic === $orders->stopAt() ? $orders->epic() : null;
        if (null !== $epic) {
            $all = $rows;
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $epic === (int) $row['epic_number']));
            if (array_all($rows, static fn (array $row): bool => TicketState::from((string) $row['state'])->isOver())) {
                return new QueueEnd(array_all($all, static fn (array $row): bool => TicketState::from((string) $row['state'])->isOver()) ? QueueEndReason::Finished : QueueEndReason::EpicComplete);
            }
        }

        for ($try = 1; true; ++$try) {
            $closed = [];
            $blockers = [];
            foreach ($rows as $row) {
                if (TicketState::Waiting->value !== $row['state']) {
                    continue;
                }
                $issue = $this->gitHub->issue($repository, (int) $row['number']);
                $this->tickets->blockedBy((int) $row['id'], $issue->openBlockers);
                if (!$issue->isOpen) {
                    $closed[] = $issue->number;
                } elseif ([] === $issue->openBlockers) {
                    return (int) $row['id'];
                } else {
                    $blockers[$issue->number] = $issue->openBlockers;
                }
            }
            $done = array_map(static fn (int $number): string => '#'.$number, array_keys($states, TicketState::Done, true));
            if ($try >= self::TRIES || [] === array_intersect($done, array_merge(...array_values($blockers)))) {
                break;
            }
            $this->clock->sleep(3);
        }

        $problems = [...self::stuck($rows, array_map(static fn (array $row): int => (int) $row['number'], array_values(array_filter($rows, static fn (array $row): bool => TicketState::Stuck->value === $row['state'])))), ...self::problems($states, $closed, $blockers)];

        return new QueueEnd([] === $problems ? QueueEndReason::Finished : QueueEndReason::Blocked, problems: $problems);
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     * @param list<int>                        $numbers
     *
     * @return list<string>
     */
    private static function stuck(array $rows, array $numbers): array
    {
        $reasons = array_column($rows, 'stuck_reason', 'number');

        return array_map(static fn (int $number): string => \sprintf('#%d is stuck: %s.', $number, str_replace('_', ' ', (string) ($reasons[$number] ?? ''))), $numbers);
    }

    /**
     * @param array<int, TicketState>  $states
     * @param list<int>                $closed
     * @param array<int, list<string>> $blockers
     *
     * @return list<string>
     */
    private static function problems(array $states, array $closed, array $blockers): array
    {
        $problems = [];
        foreach ($closed as $number) {
            $problems[] = \sprintf('#%d was closed on GitHub before anyone here worked on it.', $number);
        }

        $inCircles = [];
        foreach (Circles::find(array_map(self::numbers(...), $blockers)) as $circle) {
            $problems[] = \sprintf(
                '#%s is blocked by #%s. That is a circle, so none of them can ever start. Remove one of these blockers on GitHub.',
                $circle[0],
                implode(', which is blocked by #', [...\array_slice($circle, 1), $circle[0]]),
            );
            $inCircles += array_fill_keys($circle, true);
        }
        foreach (array_diff_key($blockers, $inCircles) as $number => $open) {
            $names = array_map(static function (string $blocker) use ($states): string {
                $state = $states[self::numbers([$blocker])[0] ?? 0] ?? null;

                return $blocker.match ($state) {
                    null => ' (not chosen for this project)',
                    TicketState::Done => ' (done here, but open on GitHub)',
                    TicketState::Skipped => ' (skipped)',
                    TicketState::Stuck => ' (stuck)',
                    default => '',
                };
            }, $open);
            $problems[] = \sprintf('#%d is blocked by %s.', $number, implode(' and ', $names));
        }

        return $problems;
    }

    /**
     * Only the blockers in this repository.
     *
     * @param list<string> $blockers
     *
     * @return list<int>
     */
    private static function numbers(array $blockers): array
    {
        return array_values(array_map(
            static fn (string $blocker): int => (int) substr($blocker, 1),
            array_filter($blockers, static fn (string $blocker): bool => str_starts_with($blocker, '#')),
        ));
    }
}
