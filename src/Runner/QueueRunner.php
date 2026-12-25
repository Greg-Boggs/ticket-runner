<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Go\GoButton;
use App\Go\Orders;
use App\Go\StartAt;
use App\Go\StopAt;
use App\Storage\GoStore;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;
use App\Storage\ReviewStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;
use App\Ticket\TicketMachine;
use App\Ticket\TicketRules;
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
        private ReviewStore $reviews,
        private NoteStore $notes,
        private NewTickets $newTickets,
        private EpicsStep $epics,
        private TicketsStep $epicTickets,
        private ReportStep $report,
        private Git $git,
        private TicketMachine $machine,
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
                // The step that you let finish may have been the last one.
                $reached = !\in_array($orders->stopAt(), [StopAt::EpicsCreated, StopAt::NextEpicTicketed, StopAt::AllEpicsTicketed], true)
                    && [] === $this->notes->all($projectId) ? $this->reached($this->projects->tickets($projectId), $orders) : null;

                return $this->end($projectId, $orders, $reached ?? new QueueEnd(QueueEndReason::Paused));
            }
            $this->newTickets->make($projectId);
            $this->passOverDocs($projectId);
            try {
                $this->stuck->label($projectId);
            } catch (GitHubException) {
                // A label is no reason to stop. It is tried again after the next ticket.
            }
            $rows = $this->projects->tickets($projectId);
            $isWithoutEpics = GoButton::isAfterDocs($rows) && !$this->projects->isSplit($projectId);
            $epic = $this->projects->epicWithoutTickets($projectId);
            // Check after making the issues, so even after a restart an epic's tickets are on GitHub before we stop.
            if (match ($orders->stopAt()) {
                StopAt::EpicsCreated => GoButton::isAfterDocs($rows) && !$isWithoutEpics,
                StopAt::NextEpicTicketed => null === $epic || $epic !== $orders->epic(),
                StopAt::AllEpicsTicketed => null === $epic,
                default => false,
            }) {
                return new QueueEnd(QueueEndReason::PlanningComplete);
            }
            if (null === $orders->ticket() && ($isWithoutEpics || null !== $epic)) {
                $this->go->busy($projectId, true);
                try {
                    $docs = $this->tickets->get((int) $rows[0]['id']);
                    $problem = null === $epic ? $this->epics->write($docs) : $this->epicTickets->write($docs, $epic);
                } finally {
                    $this->go->busy($projectId, false);
                }
                if (null !== $problem) {
                    return new QueueEnd(QueueEndReason::Blocked, problems: [$problem]);
                }
                continue;
            }
            if (null === $orders->epic() && !GoButton::isBeforeDocs($rows)) {
                $this->go->firstEpicIs($projectId, GoButton::currentEpic($rows) ?? 0);
            }
            try {
                // You may still have notes on the epic that you stop at, and those become tickets of it.
                $this->closeEpics($projectId, except: StopAt::Epic === $orders->stopAt() ? $orders->epic() : null);
            } catch (GitHubException) {
                // Like a label, this is no reason to stop. It is tried again after the next ticket, and at the end.
            }
            $next = $this->next($projectId, $orders);
            if ($next instanceof QueueEnd) {
                return $this->end($projectId, $orders, $next);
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
     * If you started the project after its docs, the ticket in their place has no work in it. The later steps still need it for their chats.
     */
    private function passOverDocs(int $projectId): void
    {
        $first = $this->projects->tickets($projectId)[0] ?? null;
        if (StartAt::Docs === $this->projects->startAt($projectId) || 'docs' !== ($first['kind'] ?? null) || TicketState::Waiting->value !== $first['state']) {
            return;
        }
        $ticket = $this->tickets->get((int) $first['id']);
        $this->gitHub->closeIssue($ticket->repository, $ticket->number);
        $step = $this->machine->next($ticket->progress, TicketEvent::BeganAfterDocs, new TicketRules(stopAtEachPr: true));
        $this->tickets->advance($ticket, $step->progress, new Happening(TicketEvent::BeganAfterDocs));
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
        $end = $this->reached($rows, $orders);
        if (null !== $end) {
            return $end;
        }
        foreach ($rows as $row) {
            if (TicketState::ReadyForYou->value === $row['state']) {
                return (int) $row['id'];
            }
        }
        if (null !== $orders->ticket()) {
            // Your notes were about this one PR, so nothing else starts, even if it got stuck.
            return new QueueEnd(QueueEndReason::Blocked, problems: self::stuck($rows, [$this->tickets->get($orders->ticket())->number]));
        }
        $epic = StopAt::Epic === $orders->stopAt() ? $orders->epic() : null;
        if (null !== $epic) {
            $rows = self::inEpic($rows, $epic);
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
     * Whether this is where you wanted to stop. It only looks at what is saved.
     *
     * @param list<array<string, scalar|null>> $rows
     */
    private function reached(array $rows, Orders $orders): ?QueueEnd
    {
        if (StopAt::Pr === $orders->stopAt()) {
            $ready = array_find($rows, static fn (array $row): bool => TicketState::ReadyForYou->value === $row['state']);
            if (null !== $ready) {
                return new QueueEnd(QueueEndReason::ReadyForYou, $this->tickets->get((int) $ready['id']));
            }
        }
        if (GoButton::isAfterDocs($rows)) {
            // The epics and tickets are still to be made.
            return null;
        }
        if (self::areOver($rows)) {
            return new QueueEnd(QueueEndReason::Finished);
        }
        $epic = StopAt::Epic === $orders->stopAt() ? $orders->epic() : null;

        return null !== $epic && self::areOver(self::inEpic($rows, $epic)) ? new QueueEnd(QueueEndReason::EpicComplete) : null;
    }

    /**
     * Notes what there is to review, if the queue stopped where you wanted it to.
     */
    private function end(int $projectId, Orders $orders, QueueEnd $end): QueueEnd
    {
        if (true === $end->ticket?->isDocs) {
            // From here on you do not have to look at each PR.
            $this->go->suggest($projectId, StopAt::Epic);
        }
        match ($end->reason) {
            QueueEndReason::ReadyForYou => null === $end->ticket?->testedCommit ? null : $this->reviews->save($projectId, StopAt::Pr, $end->ticket->testedCommit, ticketId: $end->ticket->id),
            QueueEndReason::EpicComplete => $this->reviews->save($projectId, StopAt::Epic, $this->latest($projectId), epic: $orders->epic()),
            QueueEndReason::Finished => $this->report($projectId, $orders),
            default => null,
        };
        if (QueueEndReason::Finished === $end->reason) {
            // Nothing comes after this, so here a failure counts. Notes on the whole project belong to no epic.
            $this->closeEpics($projectId);
        }

        return $end;
    }

    private function closeEpics(int $projectId, ?int $except = null): void
    {
        foreach (array_diff($this->projects->epicsToClose($projectId), [$except]) as $epic) {
            if ($this->gitHub->closeEpic($this->projects->repository($projectId), $epic)) {
                $this->projects->epicIsClosed($projectId, $epic);
            }
        }
    }

    /**
     * The report is there at once, and an agent adds a summary to it. Not after Pause, but then Go offers to do that part.
     */
    private function report(int $projectId, Orders $orders): void
    {
        $commit = $this->latest($projectId);
        $before = $this->reviews->find($projectId);
        if (null !== $before?->summary && StopAt::Project === $before->kind && $before->commit === $commit && $before->change === $this->go->get($projectId)->change) {
            return;
        }
        $this->reviews->save($projectId, StopAt::Project, $commit);
        if (!$orders->mayGoOn()) {
            return;
        }
        $this->go->busy($projectId, true);
        try {
            $this->report->write($this->tickets->get((int) $this->projects->tickets($projectId)[0]['id']));
        } finally {
            $this->go->busy($projectId, false);
        }
    }

    /**
     * The commit that the main branch is at now.
     */
    private function latest(int $projectId): string
    {
        $project = $this->projects->find($projectId) ?? throw new CannotContinue(\sprintf('There is no project %d.', $projectId));

        return $this->git->latest($project->folder, $this->gitHub->defaultBranch($project->repository));
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     */
    private static function areOver(array $rows): bool
    {
        return array_all($rows, static fn (array $row): bool => TicketState::from((string) $row['state'])->isOver());
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     *
     * @return list<array<string, scalar|null>>
     */
    private static function inEpic(array $rows, int $epic): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => $epic === (int) $row['epic_number']));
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
