<?php

declare(strict_types=1);

namespace App\Go;

use App\Project\Notes;
use App\Runner\AgentStep;
use App\Runner\Happening;
use App\Runner\StuckInARow;
use App\Storage\Database;
use App\Storage\GoStore;
use App\Storage\NoteStore;
use App\Storage\ProjectStore;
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
    private const string DOCS_TITLE = 'Write the project docs from the plan';
    private const string DOCS_BODY = <<<'BODY'
        ## Why

        The epics and tickets of the project come from its docs, so the docs come first.

        ## Acceptance criteria

        - [ ] The docs cover everything in the plan, and nothing in them contradicts it.
        - [ ] Whatever the plan leaves open is written down as an assumption.
        - [ ] Only documentation changes.
        BODY;

    private const string MAKES_EPICS = 'It creates the epics on GitHub from the docs, one issue for each. It writes no code.';

    public function __construct(
        private Database $database,
        private GoStore $store,
        private ProjectStore $projects,
        private TicketStore $tickets,
        private TicketMachine $machine,
        private StepSettingStore $settings,
        private ReviewStore $reviews,
        private NoteStore $notes,
    ) {
    }

    public function bar(int $projectId): GoBar
    {
        $state = $this->store->get($projectId);
        $rows = $this->projects->tickets($projectId);
        $notes = $this->notes->all($projectId);
        $epic = self::epicWith($notes, $rows);
        // While it works, a page that is a moment behind may still pause it. The rest has to match exactly.
        $token = $state->going ? 'going' : $this->store->version($projectId);
        if ($state->going) {
            if (self::isAfterDocs($rows)) {
                return $this->build($state, $token, true, 'Pause', static fn (): string => self::MAKES_EPICS.' Pause lets the current step finish first.');
            }
            // If you stop at the epic, it is the one that was current when you said so.
            $isRunningOut = StopAt::Epic === $state->stopAt && null !== $state->epic;

            return $this->build($state, $token, true, 'Pause', static fn (StopAt $stopAt): string => self::stops($stopAt, self::name($rows, $isRunningOut && StopAt::Epic === $stopAt ? $state->epic : $epic)).' Pause lets the current step finish first.');
        }

        $hasEpics = [] !== $this->projects->plannedEpics($projectId);
        $undecided = \count(StuckInARow::find($this->tickets->projectHistory($projectId)));
        $off = match (true) {
            [] === $rows && [] === $notes && null === $this->projects->plan($projectId) => ['Add a plan first', 'Add a plan, or choose tickets that are already on GitHub.'],
            $undecided > 0 => [1 === $undecided ? 'Decide on 1 ticket first' : \sprintf('Decide on %d tickets first', $undecided), 'Three tickets in a row got stuck, so everything stopped. Choose what to do with each one below.'],
            self::isAfterDocs($rows) && $hasEpics && [] === $notes => ['Create the tickets', 'The epics are made, but the app cannot create tickets yet. For now, choose tickets that are already on GitHub.'],
            [] !== $rows && null === $epic && [] === $notes && !self::isAfterDocs($rows) => ['All done', 'Every ticket is done or skipped.'],
            default => $this->withoutAgents($projectId),
        };
        if (null !== $off) {
            return $this->build($state, $token, false, $off[0], static fn (): string => $off[1]);
        }

        $isDocs = [] === $rows || 'docs' === (self::first($rows, static fn (TicketState $is): bool => TicketState::Waiting === $is)['kind'] ?? '');

        $isEpics = self::isAfterDocs($rows) && (!$hasEpics || NoteStore::EPIC === ($notes[0]['kind'] ?? null));
        $isMerge = 1 === \count($rows) && 'docs' === $rows[0]['kind'] && TicketState::ReadyForYou->value === $rows[0]['state'] && !$hasEpics;

        return $this->build(
            $state,
            $token,
            true,
            static fn (StopAt $stopAt): string => match (true) {
                $isDocs => 'Write the docs',
                $isMerge => 'Merge docs, create epics',
                $isEpics => 'Create the epics',
                [] !== $notes => 1 === \count($notes) ? 'Make the ticket from your notes' : \sprintf('Make %d tickets from your notes', \count($notes)),
                default => self::button($rows, (int) $epic, $stopAt),
            },
            static fn (StopAt $stopAt): string => match (true) {
                $isDocs => self::stopsAtDocs($stopAt),
                $isMerge => 'It merges the PR with the docs, and then creates the epics on GitHub from them. It writes no code.',
                $isEpics => self::MAKES_EPICS,
                default => self::stops($stopAt, self::name($rows, $epic)),
            },
        );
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
     */
    public function press(int $projectId, string $token, StopAt $stopAt, GoAction $action): bool
    {
        return $this->database->transaction(function () use ($projectId, $token, $stopAt, $action): bool {
            $bar = $this->bar($projectId);
            if (GoAction::Back === $action || $bar->token !== $token || !$bar->isOn || $bar->isGoing !== (GoAction::Go !== $action)) {
                return false;
            }
            if (GoAction::Pause === $action) {
                $this->store->pause($projectId);

                return true;
            }
            $rows = $this->projects->tickets($projectId);
            $ready = self::first($rows, static fn (TicketState $state): bool => TicketState::ReadyForYou === $state);
            if (GoAction::Go === $action && null !== $ready && null === self::first($rows, static fn (TicketState $state): bool => $state->needsRunner())) {
                // The button said that it merges this one.
                $ticket = $this->tickets->get((int) $ready['id']);
                $step = $this->machine->next($ticket->progress, TicketEvent::YouApproved, new TicketRules(stopAtEachPr: true));
                $this->tickets->advance($ticket, $step->progress, new Happening(TicketEvent::YouApproved));
            }
            if ([] === $rows && GoAction::Go === $action && [] === $this->notes->all($projectId)) {
                // The runner makes the issue, so that it is made once whatever happens.
                $this->notes->add($projectId, 0, self::DOCS_TITLE, self::DOCS_BODY, NoteStore::DOCS);
            }
            $this->store->go($projectId, $stopAt, self::epicWith($this->notes->all($projectId), $rows));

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
     */
    private function build(GoState $state, string $token, bool $isOn, string|callable $button, callable $sentence): GoBar
    {
        return new GoBar($state->going, $isOn, $state->stopAt, array_map(
            static fn (StopAt $stopAt): GoChoice => new GoChoice($stopAt, \is_string($button) ? $button : $button($stopAt), $sentence($stopAt)),
            StopAt::cases(),
        ), $token);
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
     * Whether the docs are done and there is nothing else yet.
     *
     * @param list<array<string, scalar|null>> $rows
     */
    public static function isAfterDocs(array $rows): bool
    {
        return [] !== $rows && array_all($rows, static fn (array $row): bool => 'docs' === $row['kind'] && TicketState::from((string) $row['state'])->isOver());
    }

    private static function stopsAtDocs(StopAt $stopAt): string
    {
        return StopAt::Pr === $stopAt
            ? 'It writes the docs, and stops when their PR is ready for you to read. It writes no code.'
            : 'It writes the docs, merges their PR without waiting for you, and creates the epics from them. It writes no code.';
    }

    private static function stops(StopAt $stopAt, string $epic): string
    {
        return match ($stopAt) {
            StopAt::Pr => 'It stops when the next PR has passed its tests and the AI review. You decide whether to merge it.',
            StopAt::Epic => \sprintf('It merges each PR once tests and AI review are done, and stops when every PR in %s is merged.', $epic),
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
