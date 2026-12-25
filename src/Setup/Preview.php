<?php

declare(strict_types=1);

namespace App\Setup;

use App\GitHub\CheckState;
use App\GitHub\GitHub;
use App\Prompt\Placeholder;
use App\Prompt\PromptWriter;
use App\Runner\AgentStep;
use App\Runner\AgentWork;
use App\Runner\CannotContinue;
use App\Runner\FailedLogs;
use App\Runner\PullRequests;
use App\Runner\Ticket;
use App\Storage\FindingStore;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\Ticket\TicketProgress;
use App\Ticket\TicketState;

/**
 * Writes the message of a step for a real ticket, the same way as the step itself does.
 */
final readonly class Preview
{
    public function __construct(
        private ProjectStore $projects,
        private TicketStore $tickets,
        private FindingStore $findings,
        private PromptWriter $prompts,
        private PullRequests $pullRequests,
        private FailedLogs $logs,
        private GitHub $gitHub,
    ) {
    }

    /**
     * @return array{ticket: int, text: string, notes: list<string>} the notes say what is made up, because no ticket has it now
     */
    public function of(int $projectId, AgentStep $step, string $text): array
    {
        $ticket = $this->ticket($projectId, $step);
        $notes = 0 === $ticket->id && AgentStep::Docs === $step ? ['The ticket for the docs is not made yet, so its number is an example.'] : [];
        $madeUp = static function (string $what, string $value) use ($ticket, &$notes): string {
            $notes[] = \sprintf('#%d has no %s now, so an example is shown.', $ticket->number, $what);

            return $value;
        };
        $epic = AgentStep::Tickets === $step ? $this->projects->epicWithoutTickets($projectId) ?? array_key_first($this->projects->plannedEpics($projectId)) : null;
        $commit = $ticket->testedCommit ?? ($step->carriesOn() ? $madeUp('tested commit', str_repeat('0', 40)) : null);
        $message = AgentWork::message($ticket, $step->carriesOn() ? $commit : null, $this->prompts->write($ticket, $step, [
            Placeholder::Plan->value => fn (): string => $this->projects->plan($projectId) ?? $madeUp('plan', 'What you want to have built.'),
            Placeholder::Epic->value => static fn (): string => '#'.($epic ?? $madeUp('epic', '12')),
            Placeholder::EpicText->value => function () use ($ticket, $epic, $madeUp): string {
                $issue = null === $epic ? null : $this->gitHub->issue($ticket->repository, $epic);

                return null === $issue ? $madeUp('epic', "# A part of the project\n\nWhat it is for.") : \sprintf("# %s\n\n%s", $issue->title, $issue->body);
            },
            Placeholder::AllEpics->value => fn (): string => $this->prompts->epics($projectId) ?: $madeUp('epic', '- #12 A part of the project (no tickets yet)'),
            Placeholder::Pr->value => static fn (): string => '#'.($ticket->prNumber ?? $madeUp('PR', '351')),
            Placeholder::Commit->value => static fn (): string => $commit ?? $madeUp('tested commit', str_repeat('0', 40)),
            Placeholder::Findings->value => function () use ($ticket, $madeUp): string {
                $findings = $this->findings->forTicket($ticket->id);

                return [] === $findings ? $madeUp('review findings', '1. [medium] src/Example.php:12: What is wrong, and when it goes wrong.') : PromptWriter::findings($findings);
            },
            Placeholder::TestLog->value => fn (): string => $this->log($ticket) ?? $madeUp('failed checks', "## The name of the check\n\nhttps://github.com/…\n\nThe end of its log."),
        ], $text));

        return ['ticket' => $ticket->number, 'text' => $message, 'notes' => array_values(array_unique($notes))];
    }

    /**
     * The ticket that is at this step now, or else the one that has the most of what the step needs.
     */
    private function ticket(int $projectId, AgentStep $step): Ticket
    {
        $best = null;
        $most = -1;
        foreach ($this->projects->tickets($projectId) as $row) {
            if ($step->isAboutProject() !== ('docs' === $row['kind']) && ($step->isAboutProject() || AgentStep::Build === $step)) {
                continue;
            }
            $state = TicketState::from((string) $row['state']);
            $score = match ($step) {
                AgentStep::Report => 0,
                AgentStep::Docs, AgentStep::Epics, AgentStep::Tickets => 1,
                // The first one that waits is the next one to be built.
                AgentStep::Build => TicketState::Waiting === $state && $most < 1 ? 1 : 0,
                AgentStep::FixTests => (TicketState::FixingTests === $state ? 4 : 0) + ($row['test_fixes'] > 0 ? 2 : 0),
                AgentStep::FixReview => (TicketState::FixingReview === $state ? 4 : 0) + ([] === $this->findings->forTicket((int) $row['id']) ? 0 : 2),
                AgentStep::FixConflict => TicketState::FixingConflict === $state ? 4 : 0,
                AgentStep::Review => TicketState::Reviewing === $state ? 4 : 0,
            } + (null !== $row['pr_number'] && AgentStep::Build !== $step ? 1 : 0);
            // The newest, if several will do.
            if ($score > $most || ($score === $most && AgentStep::Build !== $step && $row['id'] > $best)) {
                [$best, $most] = [(int) $row['id'], $score];
            }
        }

        if (null === $best && $step->isAboutProject()) {
            $project = $this->projects->find($projectId) ?? throw new CannotContinue(\sprintf('There is no project %d.', $projectId));

            return new Ticket(0, $projectId, 1, '', $project->repository, $project->folder, true, new TicketProgress(), null, null, null, isDocs: true);
        }

        return $this->tickets->get($best ?? throw new CannotContinue('Choose tickets first. The preview needs one to fill in.'));
    }

    private function log(Ticket $ticket): ?string
    {
        if (TicketState::FixingTests !== $ticket->progress->state) {
            return null;
        }
        $pr = $this->pullRequests->open($ticket);
        $checks = null === $pr ? null : $this->gitHub->checks($ticket->repository, $pr->commit);

        return null === $checks || CheckState::Failed !== $checks->state ? null : $this->logs->of($ticket->repository, $checks);
    }
}
