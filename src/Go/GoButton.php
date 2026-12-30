<?php

declare(strict_types=1);

namespace App\Go;

use App\GitHub\Epic;
use App\Project\Notes;
use App\Runner\AgentStep;
use App\Runner\Happening;
use App\Storage\Database;
use App\Storage\GoStore;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;
use App\Storage\ReadyStore;
use App\Storage\ReviewStore;
use App\Storage\StepSettingStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;
use App\Ticket\TicketMachine;
use App\Ticket\TicketRules;
use App\Ticket\TicketState;

/**
 * Decides what Go means now, what the button says, and what pressing it does.
 */
final readonly class GoButton
{
    private const string DOCS_BODY = <<<'BODY'
        ## Why

        The epics and tickets of the project come from its docs, so the docs come first.

        ## Acceptance criteria

        - [ ] The docs cover everything in the plan, and nothing in them contradicts it.
        - [ ] Whatever the plan leaves open is written down as an assumption.
        - [ ] Only documentation changes.
        BODY;

    private const string STANDS_FOR_ALL = <<<'BODY'
        ## Why

        The project was already under way when it was added to Ticket Runner. The chats of the steps that are about all of it belong to this issue.

        There is nothing to build here, so the app closes it at once.
        BODY;

    private const string MERGES_DOCS = 'It merges the docs PR, then creates the epics on GitHub and stops.';
    private const string MAKES_EPICS = 'It creates the epics on GitHub from the docs and stops.';
    private const string REPORTS = 'Everything is merged or skipped. An agent writes a summary of the project for the report on the review page. It changes nothing.';

    public function __construct(
        private Database $database,
        private GoStore $store,
        private ProjectStore $projects,
        private TicketStore $tickets,
        private TicketMachine $machine,
        private StepSettingStore $settings,
        private ReviewStore $reviews,
        private NoteStore $notes,
        private ReadyStore $ready,
    ) {
    }

    public function bar(int $projectId): GoBar
    {
        $state = $this->store->get($projectId);
        $rows = $this->projects->tickets($projectId);
        $notes = $this->notes->all($projectId);
        $startAt = $this->projects->startAt($projectId);
        $epic = self::epicWith($notes, $rows);
        // While it works, a page that is a moment behind may still pause it. The rest has to match exactly.
        $token = $state->going ? 'going' : $this->store->version($projectId);
        $planning = $this->planning($projectId, $rows, $notes);
        $isOver = null === $planning && [] !== $rows && null === $epic && [] === $notes;
        $isUnderWay = [] !== $rows && !self::isBeforeDocs($rows);
        $isReport = $isOver || (StartAt::Report === $startAt && !$isUnderWay);
        $name = null === $planning ? self::name($rows, $epic) : 'the first epic';
        $isMerge = self::isBeforeDocs($rows) && (TicketState::ReadyForYou->value === $rows[0]['state']
            || StopAt::EpicsCreated === $state->stopAt && StartAt::Docs === $startAt);
        $stage = $isReport ? StartAt::Report : ($isMerge ? StartAt::Epics : $planning);
        if ($state->going) {
            $stage = match ($state->stopAt) {
                StopAt::EpicsCreated => StartAt::Epics,
                StopAt::NextEpicTicketed, StopAt::AllEpicsTicketed => StartAt::Tickets,
                default => $stage,
            };
            if (null !== $stage) {
                $sentence = match (true) {
                    $isMerge && StopAt::EpicsCreated === $state->stopAt => self::MERGES_DOCS,
                    \in_array($state->stopAt, $stage->stops(), true) => self::stageSentence($stage, $state->stopAt),
                    default => self::stops($state->stopAt, $name),
                };

                return $this->build($state, $token, true, 'Pause', static fn (): string => $sentence.' Pause lets the current step finish first.', stops: [$state->stopAt]);
            }
            // If you stop at the epic, it is the one that was current when you said so.
            $isRunningOut = StopAt::Epic === $state->stopAt && null !== $state->epic;

            return $this->build($state, $token, true, 'Pause', static fn (StopAt $stopAt): string => self::stops($stopAt, $isRunningOut && StopAt::Epic === $stopAt ? self::name($rows, $state->epic) : $name).' Pause lets the current step finish first.');
        }

        $undecided = \count(self::stuck($rows));
        $off = match (true) {
            $undecided > 0 => [1 === $undecided ? 'Decide on 1 ticket first' : \sprintf('Decide on %d tickets first', $undecided), 1 === $undecided ? 'A ticket is stuck, so nothing else starts. Choose what to do with it below.' : 'Tickets are stuck, so nothing else starts. Choose what to do with each one below.'],
            $isOver && $this->hasReport($projectId, $state) => ['All done', 'Every ticket is done or skipped.'],
            default => $this->notReady($projectId) ?? $this->withoutAgents($projectId),
        };
        if (null !== $off) {
            return $this->build($state, $token, false, $off[0], static fn (): string => $off[1]);
        }
        if ([] === $rows && [] === $notes) {
            $starts = $this->starts($projectId);

            return $this->build($state, $token, true, 'Go', static fn (StopAt $stopAt): string => $starts[0]->sentences[$stopAt->value] ?? '', $starts, StopAt::cases());
        }

        $isDocs = StartAt::Docs === $startAt && ([] === $rows || (self::isBeforeDocs($rows) && TicketState::Waiting->value === $rows[0]['state']));
        $isMaking = NoteStore::TICKET === ($notes[0]['kind'] ?? null);

        return $this->build(
            $state,
            $token,
            true,
            static fn (StopAt $stopAt): string => match (true) {
                $isReport => 'Write the report',
                $isDocs => 'Write the docs',
                $isMerge => 'Merge docs, create epics',
                $isMaking => 1 === \count($notes) ? 'Make the ticket from your notes' : \sprintf('Make %d tickets from your notes', \count($notes)),
                StartAt::Epics === $planning => StartAt::Epics->label(),
                StartAt::Tickets === $planning => StartAt::Tickets->label(),
                default => self::button($rows, (int) $epic, $stopAt),
            },
            static fn (StopAt $stopAt): string => match (true) {
                $isMerge => self::MERGES_DOCS,
                null !== $stage => self::stageSentence($stage, $stopAt),
                StartAt::Docs === $startAt && !$isUnderWay => self::writesDocs($stopAt),
                default => self::stops($stopAt, $name),
            },
            stops: $stage?->stops() ?? StopAt::building(),
        );
    }

    /** @param list<Epic> $epics */
    public function queueTicketWriting(int $projectId, string $token, array $epics): bool
    {
        return $this->database->transaction(function () use ($projectId, $token, $epics): bool {
            $state = $this->store->get($projectId);
            $rows = $this->projects->tickets($projectId);
            if ($state->going || $state->busy || $token !== $this->store->version($projectId) || [] === $rows || self::isBeforeDocs($rows)) {
                return false;
            }
            foreach ($epics as $epic) {
                $this->projects->queueEmptyEpic($projectId, $epic->number, $epic->title);
            }
            $this->store->pause($projectId);

            return true;
        });
    }

    /**
     * What a new project can start with. The app cannot know what is done already, so the first step comes first.
     *
     * @return non-empty-list<GoStart>
     */
    private function starts(int $projectId): array
    {
        $hasPlan = null !== $this->projects->plan($projectId);

        return array_map(static function (StartAt $startAt) use ($hasPlan): GoStart {
            $sentences = [];
            foreach ($startAt->stops() as $stopAt) {
                $sentences[$stopAt->value] = match ($startAt) {
                    StartAt::Docs => $hasPlan ? self::writesDocs($stopAt) : 'The docs are written from your plan, so Go first takes you to the page where you add it.',
                    StartAt::Build => 'The tickets are on GitHub already. Go takes you to the page where you choose which ones to build.',
                    default => self::stageSentence($startAt, $stopAt),
                };
            }

            return new GoStart($startAt, $sentences);
        }, StartAt::cases());
    }

    private static function stageSentence(StartAt $stage, StopAt $stopAt): string
    {
        return match ($stage) {
            StartAt::Epics => self::MAKES_EPICS,
            StartAt::Tickets => StopAt::NextEpicTicketed === $stopAt
                ? 'It creates tickets on GitHub for the next epic that needs them and stops.'
                : 'It creates tickets on GitHub for every epic that needs them and stops.',
            StartAt::Report => self::REPORTS,
            default => throw new \LogicException('This step uses PR stopping points.'),
        };
    }

    private static function writesDocs(StopAt $stopAt): string
    {
        return StopAt::Pr === $stopAt
            ? 'It writes the docs, and stops when their PR is ready for you to read. It writes no code.'
            : 'It writes the docs, merges their PR without waiting for you, creates the epics and tickets, and then starts building. '.self::stops($stopAt, 'the first epic');
    }

    /**
     * Whether the report has a summary that covers everything up to now.
     */
    private function hasReport(int $projectId, GoState $state): bool
    {
        $stop = $this->reviews->find($projectId);

        return null !== $stop?->summary && StopAt::Project === $stop->kind && $stop->isNow($state);
    }

    /**
     * The next planning step, if there is one.
     *
     * @param list<array<string, scalar|null>> $rows
     * @param list<array<string, scalar|null>> $notes
     */
    private function planning(int $projectId, array $rows, array $notes): ?StartAt
    {
        $kinds = array_column($notes, 'kind');
        $startAt = $this->projects->startAt($projectId);

        return match (true) {
            StartAt::Epics === $startAt && ([] === $rows || self::isBeforeDocs($rows)) => StartAt::Epics,
            self::isAfterDocs($rows) && (\in_array(NoteStore::EPIC, $kinds, true) || !$this->projects->isSplit($projectId)) => StartAt::Epics,
            \in_array(NoteStore::PLANNED, $kinds, true) || null !== $this->projects->epicWithoutTickets($projectId) => StartAt::Tickets,
            default => null,
        };
    }

    /**
     * @return array{string, string}|null
     */
    private function notReady(int $projectId): ?array
    {
        $problems = \count($this->ready->last()?->for((string) $this->projects->find($projectId)?->repository->account)->problems ?? []);

        return match ($problems) {
            0 => null,
            1 => ['Fix 1 problem first', 'Something that agents need does not work. See the top of the page. Go comes back within some seconds after you fix it.'],
            default => [\sprintf('Fix %d problems first', $problems), 'Some things that agents need do not work. See the top of the page. Go comes back within some seconds after you fix them.'],
        };
    }

    /**
     * @return array{string, string}|null
     */
    private function withoutAgents(int $projectId): ?array
    {
        foreach (AgentStep::cases() as $step) {
            if (!$step->followsBuild() && null === $this->settings->find($projectId, $step)) {
                return ['Choose agents first', \sprintf('Nobody is chosen yet for the step "%s". You choose on the Setup page.', $step->label())];
            }
        }
        foreach ($this->settings->problems($projectId) as $step => $problem) {
            return ['Choose another agent first', \sprintf('The choice for "%s" does not work any more. %s You can change it on the Setup page.', AgentStep::from($step)->label(), $problem)];
        }

        return null;
    }

    /**
     * Does what the button said on the page that you pressed it on. If things have moved on since, it does nothing.
     *
     * @param StartAt    $startAt only counts in a new project
     * @param list<Epic> $epics   the ones that need tickets, if you start with those
     */
    public function press(int $projectId, string $token, StopAt $stopAt, GoAction $action, StartAt $startAt = StartAt::Docs, array $epics = []): bool
    {
        return $this->database->transaction(function () use ($projectId, $token, $stopAt, $action, $startAt, $epics): bool {
            $bar = $this->bar($projectId);
            if (GoAction::Back === $action || $bar->token !== $token || !$bar->isOn || $bar->isGoing !== (GoAction::Go !== $action)) {
                return false;
            }
            if (GoAction::Pause === $action) {
                $this->store->pause($projectId);

                return true;
            }
            $allowed = [] === $bar->starts ? array_map(static fn (GoChoice $choice): StopAt => $choice->stopAt, $bar->choices) : $startAt->stops();
            if (!\in_array($stopAt, $allowed, true) || (GoAction::Change === $action && 1 === \count($allowed))) {
                return false;
            }
            $rows = $this->projects->tickets($projectId);
            $ready = self::first($rows, static fn (TicketState $state): bool => TicketState::ReadyForYou === $state);
            if (GoAction::Go === $action && !\in_array($stopAt, [StopAt::NextEpicTicketed, StopAt::AllEpicsTicketed], true) && null !== $ready && null === self::first($rows, static fn (TicketState $state): bool => $state->needsRunner())) {
                // The button said that it merges this one.
                $ticket = $this->tickets->get((int) $ready['id']);
                $step = $this->machine->next($ticket->progress, TicketEvent::YouApproved, new TicketRules(stopAtEachPr: true));
                $this->tickets->advance($ticket, $step->progress, new Happening(TicketEvent::YouApproved));
            }
            if ([] !== $bar->starts) {
                if (match ($startAt) {
                    StartAt::Docs => null === $this->projects->plan($projectId),
                    StartAt::Tickets => [] === $epics,
                    StartAt::Build => true,
                    StartAt::Epics, StartAt::Report => false,
                }) {
                    return false;
                }
                $this->projects->start($projectId, $startAt);
                foreach (StartAt::Tickets === $startAt ? $epics : [] as $epic) {
                    $this->projects->addEpic($projectId, $epic->number, $epic->title);
                }
                // The runner makes the issue, so that it is made once whatever happens.
                $this->notes->add($projectId, 0, $startAt->ticket(), StartAt::Docs === $startAt ? self::DOCS_BODY : self::STANDS_FOR_ALL, NoteStore::DOCS);
            }
            $notes = $this->notes->all($projectId);
            // The runner picks the first epic to build after planning. For ticket creation, keep the selection through retries.
            $isEarly = [] === $rows || self::isBeforeDocs($rows) || null !== $this->planning($projectId, $rows, $notes);
            $pending = array_find($notes, static fn (array $note): bool => NoteStore::PLANNED === $note['kind']);
            $epic = StopAt::NextEpicTicketed === $stopAt
                ? (null === $pending ? $this->projects->epicWithoutTickets($projectId) : (int) $pending['epic_number'])
                : ($isEarly ? null : self::epicWith($notes, $rows));
            $this->store->go($projectId, $stopAt, $epic);

            return true;
        });
    }

    /**
     * Sends your notes on what is under review. For a PR they go to the agent that built it. For the rest they become tickets.
     * If things have moved on since the page was made, it does nothing.
     */
    public function sendBack(int $projectId, string $token, string $notes): bool
    {
        return $this->database->transaction(function () use ($projectId, $token, $notes): bool {
            $notes = mb_substr(trim($notes), 0, Notes::MAX_LENGTH);
            $stop = $this->reviews->find($projectId);
            if ('' === $notes || null === $stop || !$stop->isNow($this->store->get($projectId)) || $token !== $this->store->version($projectId)) {
                return false;
            }
            if (null !== $stop->ticketId) {
                $ticket = $this->tickets->get($stop->ticketId);
                if (TicketState::ReadyForYou !== $ticket->progress->state) {
                    return false;
                }
                $step = $this->machine->next($ticket->progress, TicketEvent::YouSentNotes, new TicketRules(stopAtEachPr: true));
                $this->tickets->advance($ticket, $step->progress, new Happening(TicketEvent::YouSentNotes, $notes));
                $this->store->go($projectId, StopAt::Pr, null, $ticket->id);

                return true;
            }
            foreach (Notes::tickets($notes) as $new) {
                $this->notes->add($projectId, $stop->epic ?? 0, $new['title'], \sprintf("%s\n\nThis came out of the review at commit %s.", $new['body'], $stop->commit));
            }
            $this->store->go($projectId, $stop->kind, $stop->epic);

            return true;
        });
    }

    /**
     * The epic to work on next. New tickets from your notes come before anything else.
     *
     * @param list<array<string, scalar|null>> $notes
     * @param list<array<string, scalar|null>> $rows
     */
    private static function epicWith(array $notes, array $rows): ?int
    {
        return [] === $notes ? self::currentEpic($rows) : (int) $notes[0]['epic_number'];
    }

    /**
     * @param string|callable(StopAt): string $button
     * @param callable(StopAt): string        $sentence
     * @param list<GoStart>                   $starts
     * @param non-empty-list<StopAt>          $stops
     */
    private function build(GoState $state, string $token, bool $isOn, string|callable $button, callable $sentence, array $starts = [], array $stops = [StopAt::Pr, StopAt::Epic, StopAt::Project]): GoBar
    {
        $initialStops = [] === $starts ? $stops : $starts[0]->startAt->stops();
        $fallback = \in_array(StopAt::Epic, $initialStops, true) ? StopAt::Epic : $initialStops[0];
        $stopAt = \in_array($state->stopAt, $initialStops, true) ? $state->stopAt : $fallback;

        return new GoBar($state->going, $isOn, $stopAt, array_map(
            static fn (StopAt $stopAt): GoChoice => new GoChoice($stopAt, \is_string($button) ? $button : $button($stopAt), $sentence($stopAt)),
            $stops,
        ), $token, $starts);
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     */
    private static function button(array $rows, int $epic, StopAt $stopAt): string
    {
        $active = self::first($rows, static fn (TicketState $state): bool => $state->needsRunner());
        if (null !== $active) {
            return TicketState::Merging->value === $active['state']
                ? \sprintf('Merge PR #%d', $active['pr_number'])
                : \sprintf('Carry on with #%d', $active['number']);
        }
        $ready = self::first($rows, static fn (TicketState $state): bool => TicketState::ReadyForYou === $state);
        $next = self::nextTicket($rows, $ready, StopAt::Epic === $stopAt ? $epic : null);
        if (null !== $ready) {
            return \sprintf(null === $next ? 'Merge PR #%d' : 'Merge PR #%d, start #%d', $ready['pr_number'], $next['number'] ?? 0);
        }
        if (null === $next) {
            return 'Look again';
        }
        $isUntouched = null === self::first(
            array_values(array_filter($rows, static fn (array $row): bool => (int) $row['epic_number'] === (int) $next['epic_number'])),
            static fn (TicketState $state): bool => TicketState::Waiting !== $state,
        );

        return $isUntouched && 0 !== (int) $next['epic_number']
            ? \sprintf('Start epic %d', array_search((int) $next['epic_number'], self::epics($rows), true) + 1)
            : \sprintf('Start #%d', $next['number']);
    }

    /**
     * The tickets that you have to decide on before anything else happens.
     *
     * @param list<array<string, scalar|null>> $rows
     *
     * @return list<array<string, scalar|null>>
     */
    public static function stuck(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => TicketState::Stuck->value === $row['state']));
    }

    /**
     * Whether the docs are done and there is nothing else yet.
     *
     * @param list<array<string, scalar|null>> $rows
     */
    public static function isAfterDocs(array $rows): bool
    {
        return [] !== $rows && array_all($rows, static fn (array $row): bool => 'docs' === $row['kind'] && TicketState::from((string) $row['state'])->isOver());
    }

    /**
     * Whether the docs are still to be written or merged.
     *
     * @param list<array<string, scalar|null>> $rows
     */
    public static function isBeforeDocs(array $rows): bool
    {
        return [] !== $rows && 'docs' === $rows[0]['kind'] && !TicketState::from((string) $rows[0]['state'])->isOver();
    }

    private static function stops(StopAt $stopAt, string $epic): string
    {
        return match ($stopAt) {
            StopAt::Pr => 'It stops when the next PR has passed its tests and the AI review. You decide whether to merge it.',
            StopAt::Epic => \sprintf('It merges each PR once tests and AI review are done, and stops when every PR in %s is merged.', $epic),
            StopAt::EpicsCreated, StopAt::NextEpicTicketed, StopAt::AllEpicsTicketed => throw new \LogicException('Planning has its own description.'),
            StopAt::Project => 'It merges every PR in every epic without waiting for you, and stops when the whole project is merged.',
        };
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     */
    private static function name(array $rows, ?int $epic): string
    {
        $at = array_search($epic, self::epics($rows), true);

        return null === $epic || 0 === $epic || false === $at ? 'this list' : 'epic '.($at + 1);
    }

    /**
     * The first epic that is not complete. A stuck ticket never counts as complete.
     *
     * @param list<array<string, scalar|null>> $rows
     */
    public static function currentEpic(array $rows): ?int
    {
        $row = self::first($rows, static fn (TicketState $state): bool => !$state->isOver());

        return null === $row ? null : (int) $row['epic_number'];
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     *
     * @return list<int>
     */
    private static function epics(array $rows): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (array $row): int => (int) $row['epic_number'], $rows))));
    }

    /**
     * The ticket that comes next, going by the blockers that GitHub named last time.
     *
     * @param list<array<string, scalar|null>> $rows
     * @param array<string, scalar|null>|null  $merging a ticket that will be done by then
     *
     * @return array<string, scalar|null>|null
     */
    private static function nextTicket(array $rows, ?array $merging, ?int $epic): ?array
    {
        $done = [];
        foreach ($rows as $row) {
            if (TicketState::Done->value === $row['state'] || $row['number'] === ($merging['number'] ?? null)) {
                $done[] = '#'.$row['number'];
            }
        }
        foreach ($rows as $row) {
            if (TicketState::Waiting->value === $row['state']
                && (null === $epic || $epic === (int) $row['epic_number'])
                && [] === array_diff(array_filter((array) json_decode((string) $row['blocked_by'], true), is_string(...)), $done)
            ) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     * @param callable(TicketState): bool      $matches
     *
     * @return array<string, scalar|null>|null
     */
    private static function first(array $rows, callable $matches): ?array
    {
        return array_find($rows, static fn (array $row): bool => $matches(TicketState::from((string) $row['state'])));
    }
}
