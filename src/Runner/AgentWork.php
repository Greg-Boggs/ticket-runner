<?php

declare(strict_types=1);

namespace App\Runner;

use App\Storage\JobStore;
use App\Storage\StepSettingStore;
use App\T3\Outcome;
use App\T3\OutcomeKind;
use App\T3\T3;
use App\T3\T3Exception;
use App\T3\Thread;
use App\T3\ThreadStatus;
use App\Ticket\TicketEvent;
use Symfony\Component\Clock\ClockInterface;

/**
 * Gives an agent one job and records it, whatever the step.
 *
 * The app can stop at any moment, so a step always calls resume() before it starts or sends anything.
 */
final readonly class AgentWork
{
    /** The outcome of a job that the app wrote down but never got to T3. */
    private const string NEVER_STARTED = 'never_started';

    private const int POLL = 10;

    /** T3 can be away for a moment. This many failures in a row is something else. */
    private const int MAX_ERRORS = 10;

    /** How long T3 gets to resume a thread that was interrupted. */
    private const int GRACE = 120;

    /** For sending a result again, which is one short turn. */
    private const int RESUBMIT_LIMIT = 600;

    public function __construct(
        private T3 $t3,
        private JobStore $jobs,
        private StepSettingStore $settings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Picks up the job that this step gave out before the app stopped. Null means that there is none, so it is safe to start one.
     *
     * @param array<string, mixed> $schema
     */
    public function resume(Ticket $ticket, AgentStep $step, array $schema): ?Work
    {
        $job = $this->jobs->current($ticket->id, $step->value);
        if (null === $job || \in_array($job['outcome'], [self::NEVER_STARTED, OutcomeKind::Refused->value], true)) {
            return null;
        }
        $id = (int) $job['id'];
        $commit = (string) $job['commit_before'];
        if (null !== $job['outcome']) {
            return new Work(self::finished($job), $commit);
        }

        $thread = null === $job['thread']
            ? $this->t3->find($ticket->folder, self::title($ticket, $step, $id), self::branch($ticket, $step, (int) $job['attempt']))
            : $this->t3->show((string) $job['thread']);
        // A new thread always has our message in it. An old one has it if there was a run since.
        if (null === $thread || (null !== $job['runs_before'] && $thread->runs <= $job['runs_before'] && !$thread->status->isWorking())) {
            $this->jobs->finish($id, self::NEVER_STARTED, null);

            return null;
        }
        if (null === $job['thread']) {
            $this->jobs->useThread($id, $thread->id);
        }
        $setting = $this->setting($ticket, $step);
        $deadline = (new \DateTimeImmutable((string) $job['started_at']))->getTimestamp() + $setting->timeLimit;

        return new Work($this->close($id, $this->watch($thread, $deadline, $schema)), $commit);
    }

    /**
     * Starts a new thread in its own worktree.
     *
     * @param array<string, mixed> $schema
     */
    public function start(Ticket $ticket, AgentStep $step, string $commit, string $prompt, array $schema): Work
    {
        $setting = $this->setting($ticket, $step);
        $attempt = $this->attempt($ticket, $step);
        $job = $this->open($ticket, $step, $attempt, $commit, $prompt, $setting);

        return new Work($this->close($job, $this->t3->start(
            $ticket->folder,
            self::title($ticket, $step, $job),
            $prompt,
            $setting->agent,
            $commit,
            self::branch($ticket, $step, $attempt),
            $schema,
            $setting->timeLimit,
        )), $commit);
    }

    /**
     * Carries on in the thread that built the ticket, from the given commit of its branch.
     *
     * @param array<string, mixed> $schema
     */
    public function carryOn(Ticket $ticket, AgentStep $step, string $commit, string $prompt, array $schema): Work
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
        $runs = $this->t3->show($thread)->runs;
        $job = $this->open($ticket, $step, $this->attempt($ticket, $step), $commit, $prompt, $setting, $thread, $runs);

        return new Work($this->close($job, $this->t3->send($thread, $prompt, $schema, $setting->timeLimit)), $commit);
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
            OutcomeKind::Refused => throw new CannotContinue('T3 turned the job down: '.$outcome->message),
            OutcomeKind::Unknown => throw new CannotContinue('The app lost contact with T3. The agent may still be working, and the app will look for it when you run it again. '.$outcome->message),
        };
    }

    /**
     * Waits for a thread without sending it anything, because T3 resumes interrupted threads by itself.
     *
     * @param array<string, mixed> $schema
     */
    private function watch(Thread $thread, int $deadline, array $schema): Outcome
    {
        $since = $this->clock->now()->getTimestamp();
        $errors = 0;
        while (true) {
            $now = $this->clock->now()->getTimestamp();
            if ($thread->hasQuestion) {
                return new Outcome(OutcomeKind::AskedQuestion, $thread->id, message: 'The agent asked a question. '.$thread->link);
            }
            if (!$thread->status->isWorking() && (ThreadStatus::Interrupted !== $thread->status || $now - $since >= self::GRACE)) {
                break;
            }
            if ($thread->status->isWorking() && $now >= $deadline) {
                return new Outcome(OutcomeKind::TimedOut, $thread->id, message: 'The agent was still working when its time was up.');
            }
            $this->clock->sleep(self::POLL);
            try {
                $thread = $this->t3->show($thread->id);
                $errors = 0;
            } catch (T3Exception $e) {
                if (++$errors >= self::MAX_ERRORS) {
                    throw $e;
                }
            }
        }

        return match ($thread->status) {
            ThreadStatus::Completed, ThreadStatus::Idle => $this->t3->send(
                $thread->id,
                'The app was stopped before it received the result of your last job. Do no more work. Submit that result again in the required format.',
                $schema,
                self::RESUBMIT_LIMIT,
            ),
            default => new Outcome(OutcomeKind::Failed, $thread->id, message: \sprintf('The thread is %s. %s', str_replace('_', ' ', $thread->status->value), $thread->link)),
        };
    }

    /**
     * @param array<string, scalar|null> $job
     */
    private static function finished(array $job): Outcome
    {
        $kind = OutcomeKind::from((string) $job['outcome']);
        $result = [];
        foreach ((array) json_decode((string) $job['result'], true) as $name => $value) {
            $result[(string) $name] = $value;
        }
        $thread = null === $job['thread'] ? null : (string) $job['thread'];

        return OutcomeKind::Completed === $kind
            ? new Outcome($kind, $thread, $result)
            : new Outcome($kind, $thread, message: \is_string($result['message'] ?? null) ? $result['message'] : '');
    }

    private static function title(Ticket $ticket, AgentStep $step, int $job): string
    {
        return \sprintf('#%d %s (%s, job %d)', $ticket->number, $ticket->title, str_replace('_', ' ', $step->value), $job);
    }

    private static function branch(Ticket $ticket, AgentStep $step, int $attempt): string
    {
        return AgentStep::Review === $step ? $ticket->reviewBranch($attempt) : $ticket->branch();
    }

    /**
     * A job that never started keeps its number for the next one. T3 then refuses the branch if it did start after all.
     */
    private function attempt(Ticket $ticket, AgentStep $step): int
    {
        return 1 + \count(array_filter(
            $this->jobs->forTicket($ticket->id),
            static fn (array $job): bool => $step->value === $job['step'] && self::NEVER_STARTED !== $job['outcome'],
        ));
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

    private function open(Ticket $ticket, AgentStep $step, int $attempt, string $commit, string $prompt, StepSetting $setting, ?string $thread = null, ?int $runs = null): int
    {
        $agent = $setting->agent;

        return $this->jobs->start($ticket->id, $step->value, $attempt, $prompt, $agent->agent, $agent->model, $agent->effort(), $commit, $thread, $runs);
    }

    private function close(int $job, Outcome $outcome): Outcome
    {
        if (null !== $outcome->threadId) {
            $this->jobs->useThread($job, $outcome->threadId);
        }
        // The agent may still be working, so the job stays open for resume().
        if (OutcomeKind::Unknown !== $outcome->kind) {
            $this->jobs->finish($job, $outcome->kind->value, $outcome->result ?? ['message' => $outcome->message]);
        }

        return $outcome;
    }
}
