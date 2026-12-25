<?php

declare(strict_types=1);

namespace App\Runner;

use App\Storage\JobStore;
use App\Storage\StepSettingStore;
use App\T3\Outcome;
use App\T3\OutcomeKind;
use App\T3\T3;
use App\Ticket\TicketEvent;

/**
 * Gives an agent one job and records it, whatever the step.
 */
final readonly class AgentWork
{
    public function __construct(
        private T3 $t3,
        private JobStore $jobs,
        private StepSettingStore $settings,
    ) {
    }

    /**
     * Starts a new thread in its own worktree.
     *
     * @param array<string, mixed> $schema
     */
    public function start(Ticket $ticket, AgentStep $step, int $attempt, string $prompt, array $schema, string $base, string $branch): Outcome
    {
        $setting = $this->setting($ticket, $step);
        $job = $this->open($ticket, $step, $attempt, $prompt, $setting);
        $title = \sprintf('#%d %s (%s, job %d)', $ticket->number, $ticket->title, str_replace('_', ' ', $step->value), $job);

        return $this->close($job, $this->t3->start($ticket->folder, $title, $prompt, $setting->agent, $base, $branch, $schema, $setting->timeLimit));
    }

    /**
     * Carries on in the thread that built the ticket, from the given commit of its branch.
     *
     * @param array<string, mixed> $schema
     */
    public function carryOn(Ticket $ticket, AgentStep $step, int $attempt, string $commit, string $prompt, array $schema): Outcome
    {
        $thread = $ticket->buildThread ?? throw new CannotContinue(\sprintf('The app does not know which thread built #%d.', $ticket->number));
        $setting = $this->setting($ticket, $step);
        // Someone else may have pushed. The agent would then look at its own old copy, and say that a real problem is not there.
        $prompt = <<<PROMPT
            The branch {$ticket->branch()} is now at commit {$commit}. If your worktree is not at that commit, someone else pushed. Fetch the branch and move to it before you do anything else.

            {$prompt}
            PROMPT;
        // The thread keeps the model of its last job, so set it every time.
        $this->t3->configure($thread, $setting->agent);
        $job = $this->open($ticket, $step, $attempt, $prompt, $setting);

        return $this->close($job, $this->t3->send($thread, $prompt, $schema, $setting->timeLimit));
    }

    /**
     * Turns anything but a finished agent into what it means for the ticket. Null means that the agent finished.
     */
    public static function problem(Outcome $outcome): ?Happening
    {
        return match ($outcome->kind) {
            OutcomeKind::Completed, OutcomeKind::BadResult => null,
            OutcomeKind::AskedQuestion => new Happening(TicketEvent::AgentAskedQuestion, $outcome->message),
            OutcomeKind::TimedOut => new Happening(TicketEvent::AgentTimedOut, $outcome->message),
            OutcomeKind::Failed => new Happening(TicketEvent::AgentFailed, $outcome->message),
            OutcomeKind::Refused, OutcomeKind::Unknown => throw new CannotContinue('T3 did not confirm the job: '.$outcome->message),
        };
    }

    /**
     * The steps that fix something use the build step's agent unless they have their own.
     */
    private function setting(Ticket $ticket, AgentStep $step): StepSetting
    {
        $setting = $this->settings->find($ticket->projectId, $step);
        if (null === $setting && $step->carriesOn()) {
            $setting = $this->settings->find($ticket->projectId, AgentStep::Build);
        }

        return $setting ?? throw new CannotContinue(\sprintf('Choose an agent for the %s step first.', str_replace('_', ' ', $step->value)));
    }

    private function open(Ticket $ticket, AgentStep $step, int $attempt, string $prompt, StepSetting $setting): int
    {
        $agent = $setting->agent;

        return $this->jobs->start($ticket->id, $step->value, $attempt, $prompt, $agent->agent, $agent->model, $agent->effort());
    }

    private function close(int $job, Outcome $outcome): Outcome
    {
        if (null !== $outcome->threadId) {
            $this->jobs->useThread($job, $outcome->threadId);
        }
        $this->jobs->finish($job, $outcome->kind->value, $outcome->result ?? ['message' => $outcome->message]);

        return $outcome;
    }
}
