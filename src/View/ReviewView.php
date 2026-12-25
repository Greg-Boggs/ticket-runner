<?php

declare(strict_types=1);

namespace App\View;

use App\GitHub\CheckState;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Go\StartAt;
use App\Go\Stop;
use App\Go\StopAt;
use App\Project\Project;
use App\Runner\AgentStep;
use App\Storage\FindingStore;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\ReviewStore;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;
use App\Ticket\TicketState;
use Psr\Clock\ClockInterface;

/**
 * What you need to know to decide, at the place where Go last stopped for you.
 */
final readonly class ReviewView
{
    /** The page looks for changes every 2 seconds, which is too often to ask GitHub. */
    private const int ASK_AGAIN = 30;

    public function __construct(
        private ReviewStore $reviews,
        private ProjectStore $projects,
        private TicketStore $tickets,
        private JobStore $jobs,
        private FindingStore $findings,
        private GitHub $gitHub,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{stop: Stop, title: string, about: string, epics: list<array{number: int, title: string, tickets: list<array<string, mixed>>}>, skipped: list<array<string, mixed>>}|null null before the first stop
     */
    public function of(Project $project): ?array
    {
        $stop = $this->reviews->find($project->id);
        if (null === $stop) {
            return null;
        }
        $stop = $this->withTests($project, $stop);
        $results = $this->jobs->results($project->id, AgentStep::Build, AgentStep::Docs);
        $fixes = $this->jobs->results($project->id, AgentStep::FixReview);
        $open = $this->findings->notFixed($project->id);

        $epics = [];
        $skipped = [];
        $merged = 0;
        $startAt = $this->projects->startAt($project->id);
        $title = $project->name.' is complete';
        $all = $this->projects->tickets($project->id);
        $numbers = array_values(array_unique(array_filter(array_map(static fn (array $row): int => (int) $row['epic_number'], $all))));
        foreach ($all as $row) {
            $number = (int) $row['epic_number'];
            if (match ($stop->kind) {
                StopAt::Pr => $row['id'] !== $stop->ticketId,
                StopAt::Epic => $number !== $stop->epic,
                StopAt::Project => false,
                default => throw new \LogicException('Planning does not create a PR review.'),
            }) {
                continue;
            }
            $id = (int) $row['id'];
            $state = TicketState::from((string) $row['state']);
            $epic = 'docs' === $row['kind'] ? $startAt->part() : (0 === $number ? 'No epic' : \sprintf('Epic %d of %d: %s', (int) array_search($number, $numbers, true) + 1, \count($numbers), (string) $row['epic_title'] ?: '#'.$number));
            $ticket = [
                'number' => (int) $row['number'],
                'title' => (string) $row['title'],
                'prNumber' => null === $row['pr_number'] ? null : (int) $row['pr_number'],
                'state' => JobView::words($state->value),
                'findings' => $open[$id] ?? [],
            ];
            if (StopAt::Pr === $stop->kind) {
                $title = \sprintf('PR #%d: %s', $row['pr_number'], $row['title']);
            } elseif (StopAt::Epic === $stop->kind) {
                $title = 0 === $number ? 'The tickets without an epic are complete' : $epic.' is complete';
            }
            if (TicketState::Skipped === $state) {
                $skipped[] = $ticket + ['why' => $this->whySkipped($id)];
                continue;
            }
            $merged += TicketState::Done === $state && null !== $row['pr_number'] ? 1 : 0;
            $result = $results[$id] ?? null;
            $key = 'docs' === $row['kind'] ? 'docs' : $number;
            $epics[$key] ??= ['number' => $number, 'title' => $epic, 'tickets' => []];
            $epics[$key]['tickets'][] = $ticket + [
                'summary' => self::text($result, 'summary') ?: match (true) {
                    'docs' === $row['kind'] && StartAt::Docs !== $startAt => 'The project was already under way, so this ticket changed nothing.',
                    $this->isFinishedByHand($id) => 'You finished this one yourself.',
                    default => 'The agent did not say what it changed.',
                },
                'notes' => self::text($fixes[$id] ?? null, 'summary'),
                // Your notes can have changed how it works.
                'try' => self::text($fixes[$id] ?? null, 'try') ?: self::text($result, 'try'),
                'undone' => self::text($result, 'undone'),
                'chat' => null === $result ? null : $result['job'],
            ];
        }

        return [
            'stop' => $stop,
            'title' => $title,
            'about' => StopAt::Pr === $stop->kind
                ? 'The AI has reviewed it, and its findings are dealt with.'
                : \sprintf('%s%d %s merged, %d %s skipped.', StopAt::Project === $stop->kind && [] !== $numbers ? \sprintf('%d %s, ', \count($numbers), 1 === \count($numbers) ? 'epic' : 'epics') : '', $merged, 1 === $merged ? 'PR' : 'PRs', \count($skipped), 1 === \count($skipped) ? 'ticket' : 'tickets'),
            'epics' => array_values($epics),
            'skipped' => $skipped,
        ];
    }

    /**
     * Asks GitHub about the commit under review and no other. Once its tests have passed there is no need to ask again.
     */
    private function withTests(Project $project, Stop $stop): Stop
    {
        $isRecent = null !== $stop->askedAt && $this->clock->now()->getTimestamp() - $stop->askedAt->getTimestamp() < self::ASK_AGAIN;
        if (CheckState::Passed === $stop->tests || $isRecent) {
            return $stop;
        }
        // Noted first, so that a second page does not ask at the same time.
        $this->reviews->asking($stop);
        try {
            $this->reviews->saveTests($stop, $this->gitHub->checks($project->repository, $stop->commit)->state);
        } catch (GitHubException) {
            // The page shows what GitHub said before, if anything.
        }

        return $this->reviews->find($project->id) ?? $stop;
    }

    /**
     * What it was stuck on when you skipped it.
     */
    private function whySkipped(int $ticket): string
    {
        $stuck = array_find(array_reverse($this->tickets->history($ticket)), static fn (array $row): bool => TicketState::Stuck->value === $row['state']);
        if (null === $stuck) {
            return 'You skipped it.';
        }
        $detail = trim((string) $stuck['detail']);

        return \sprintf('You skipped it when it was stuck. %s%s', ucfirst(JobView::words((string) $stuck['event'])), '' === $detail ? '.' : ': '.$detail);
    }

    private function isFinishedByHand(int $ticket): bool
    {
        return array_any($this->tickets->history($ticket), static fn (array $row): bool => TicketEvent::YouFinishedByHand->value === $row['event']);
    }

    /**
     * @param array<mixed>|null $result
     */
    private static function text(?array $result, string $name): string
    {
        return \is_string($result[$name] ?? null) ? trim($result[$name]) : '';
    }
}
