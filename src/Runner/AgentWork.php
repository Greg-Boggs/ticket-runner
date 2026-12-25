<?php

declare(strict_types=1);

namespace App\Runner;

use App\Storage\JobStore;
use App\Storage\StepSettingStore;
use App\Storage\TicketStore;
use App\T3\Outcome;
use App\T3\OutcomeKind;
use App\T3\T3;
use App\T3\T3Exception;
use App\T3\Thread;
use App\T3\ThreadGone;
use App\T3\ThreadStatus;
use App\T3\UsageLimit;
use App\Ticket\TicketEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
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

    private const string RESUBMIT = 'The app did not receive the result of your last job. Do no more work. Submit that result again in the required format.';

    /** For sending a result again, which is one short turn. */
    private const int RESUBMIT_LIMIT = 600;

    /** How often to look at a thread that waits for a usage limit. */
    private const int LIMIT_POLL = 5 * 60;

    /** How long after the reset T3 gets to resume the thread. */
    private const int LIMIT_GRACE = 30 * 60;

    /** Claude does not say when its limit resets. A session's limit lasts 5 hours at most. */
    private const int UNKNOWN_RESET = 5 * 60 * 60;

    public function __construct(
        private T3 $t3,
        private JobStore $jobs,
        private TicketStore $tickets,
        private StepSettingStore $settings,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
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

        $thread = $this->thread($ticket, $job);
        // A new thread always has our message in it. An old one has it if there was a run since.
        if (null === $thread || (null !== $job['runs_before'] && $thread->runs <= $job['runs_before'] && !$thread->status->isWorking())) {
            $this->jobs->finish($id, self::NEVER_STARTED, null);

            return null;
        }
        if (null === $job['thread']) {
            $this->jobs->useThread($id, $thread->id);
        }

        return new Work($this->close($id, $this->watch($ticket, $id, $this->setting($ticket, $step)->timeLimit, $thread, $schema)), $commit);
    }

    /**
     * Looks up a job's thread in T3, even if T3 never got to say which one it was.
     *
     * @param array<string, scalar|null> $job
     */
    public function thread(Ticket $ticket, array $job): ?Thread
    {
        if (null !== $job['thread']) {
            return $this->t3->show((string) $job['thread']);
        }
        $step = AgentStep::from((string) $job['step']);

        return $this->t3->find($ticket->folder, self::title($ticket, $step, (int) $job['id']), self::branch($ticket, $step, (int) $job['attempt']));
    }

    /**
     * Two tickets never have an agent at work at the same time. T3 has no command to stop one, so this can only refuse.
     */
    public function requireAlone(Ticket $ticket): void
    {
        foreach ($this->jobs->unsettled($ticket->id) as $job) {
            $other = $this->tickets->get((int) $job['ticket_id']);
            if ($this->isWorking($other, $job)) {
                throw new CannotContinue(\sprintf('An agent is still working on #%d of %s. Stop it in its chat, or wait until it is done.', $other->number, $other->repository->name));
            }
        }
    }

    /**
     * Whether an agent is at work on this ticket now, even if the app has given up on it.
     */
    public function isWorkingOn(Ticket $ticket): bool
    {
        $job = $this->jobs->last($ticket->id);

        return null !== $job && $this->isWorking($ticket, $job);
    }

    /**
     * @param array<string, scalar|null> $job
     */
    private function isWorking(Ticket $ticket, array $job): bool
    {
        $thread = $job['thread'] ?? $this->thread($ticket, $job)?->id;

        return null !== $thread && $this->t3->isWorking((string) $thread);
    }

    /**
     * Whether an agent was ever asked to build this ticket. Its branch exists then, and T3 would refuse to start another one.
     */
    public function hasBuilt(Ticket $ticket): bool
    {
        return null !== $this->jobs->last($ticket->id, $ticket->firstStep()->value);
    }

    /**
     * Starts a new thread in its own worktree.
     *
     * @param array<string, mixed> $schema
     * @param int|null             $epic   the epic that it is about, if it is not about the ticket itself
     */
    public function start(Ticket $ticket, AgentStep $step, string $commit, string $prompt, array $schema, ?int $epic = null): Work
    {
        $this->requireAlone($ticket);
        $prompt = self::message($ticket, null, $prompt);
        $setting = $this->setting($ticket, $step);
        $attempt = $this->attempt($ticket, $step);
        $job = $this->open($ticket, $step, $attempt, $commit, $prompt, $setting, epic: $epic);

        $outcome = $this->t3->start(
            $ticket->folder,
            self::title($ticket, $step, $job),
            $prompt,
            $setting->agent,
            $commit,
            self::branch($ticket, $step, $attempt),
            $schema,
            $setting->timeLimit,
        );

        return new Work($this->close($job, $this->waitOut($ticket, $job, $setting, $outcome, $schema)), $commit);
    }

    /**
     * Carries on in the thread that built the ticket.
     *
     * @param string|null          $commit where its branch is now. Null leaves the agent with what it has, pushed or not
     * @param array<string, mixed> $schema
     */
    public function carryOn(Ticket $ticket, AgentStep $step, ?string $commit, string $prompt, array $schema): Work
    {
        try {
            $thread = $this->buildThread($ticket);
        } catch (ThreadGone) {
            $thread = null;
        }
        if (null === $thread) {
            return new Work(new Outcome(OutcomeKind::Failed, message: 'The chat that built this ticket is no longer in T3 Code, so no agent can carry on with it.'), (string) $commit);
        }
        if ($thread->status->isWorking() && !$thread->hasQuestion) {
            throw new CannotContinue(\sprintf('The agent is still working on #%d. Wait until it is done, or stop it in its chat.', $ticket->number));
        }
        $this->requireAlone($ticket);
        $setting = $this->setting($ticket, $step);
        $prompt = self::message($ticket, $commit, $prompt);
        // The thread keeps the model of its last job, so set it every time.
        $this->t3->configure($thread->id, $setting->agent);
        // An answer to a question does not count as a new run.
        $runs = $thread->hasQuestion ? $thread->runs - 1 : $thread->runs;
        $job = $this->open($ticket, $step, $this->attempt($ticket, $step), $commit, $prompt, $setting, $thread->id, $runs);

        $outcome = $this->t3->send($thread->id, $prompt, $schema, $setting->timeLimit);

        return new Work($this->close($job, $this->waitOut($ticket, $job, $setting, $outcome, $schema)), (string) $commit);
    }

    /**
     * T3 does not say which thread it started if the app stopped waiting for it, so the ticket may not know.
     */
    private function buildThread(Ticket $ticket): ?Thread
    {
        if (null !== $ticket->buildThread) {
            return $this->t3->show($ticket->buildThread);
        }
        $job = $this->jobs->last($ticket->id, $ticket->firstStep()->value);

        return null === $job ? null : $this->thread($ticket, $job);
    }

    /**
     * The whole message that an agent gets.
     *
     * @param string|null $commit where the ticket's branch is now, for an agent that carries on in its own worktree
     */
    public static function message(Ticket $ticket, ?string $commit, string $prompt): string
    {
        if (null !== $commit) {
            // Someone else may have pushed. The agent would then look at its own old copy, and say that a real problem is not there.
            $prompt = "The branch {$ticket->branch()} is now at commit {$commit}. If your worktree is not at that commit, someone else pushed. Fetch the branch and move to it before you do anything else.\n\n".$prompt;
        }

        return null === $ticket->note ? $prompt : $prompt."\n\n# A note from the person in charge\n\nThis comes first where it says something else than the text above.\n\n".$ticket->note;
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
            OutcomeKind::UsageLimit => new Happening(TicketEvent::AgentStayedLimited, $outcome->message),
            OutcomeKind::Refused => throw new CannotContinue('T3 turned the job down: '.$outcome->message),
            OutcomeKind::Unknown => throw new LostContact('The app lost contact with T3. The agent may still be working, and the app will look for it when you run it again. '.$outcome->message),
        };
    }

    /**
     * A usage limit is a pause and not an answer, so it goes on until the thread has one.
     *
     * @param array<string, mixed> $schema
     */
    private function waitOut(Ticket $ticket, int $job, StepSetting $setting, Outcome $outcome, array $schema): Outcome
    {
        if (OutcomeKind::UsageLimit !== $outcome->kind || null === $outcome->threadId) {
            return $outcome;
        }
        $this->jobs->useThread($job, $outcome->threadId);

        return $this->watch($ticket, $job, $setting->timeLimit, $this->t3->show($outcome->threadId), $schema);
    }

    /**
     * Waits for a thread without sending it anything, because T3 resumes interrupted and limited threads by itself.
     *
     * @param array<string, mixed> $schema
     */
    private function watch(Ticket $ticket, int $jobId, int $timeLimit, Thread $thread, array $schema): Outcome
    {
        $since = $this->clock->now()->getTimestamp();
        $errors = 0;
        while (true) {
            $now = $this->clock->now()->getTimestamp();
            $limit = $this->limit($thread);
            if ($thread->hasQuestion) {
                return new Outcome(OutcomeKind::AskedQuestion, $thread->id, message: 'The agent asked a question. '.$thread->link);
            }
            if (null !== $limit) {
                $giveUp = $this->pause($ticket, $jobId, $thread, $limit);
                if ($now >= $giveUp) {
                    return new Outcome(OutcomeKind::UsageLimit, $thread->id, message: \sprintf(
                        'The agent hit a usage limit and has not carried on. Turn on "Resume after usage limits" in T3 Code\'s settings for next time. T3 said: %s',
                        $thread->error,
                    ));
                }
            } else {
                $paused = $this->unpause($jobId);
                if (ThreadStatus::Completed === $thread->status || ThreadStatus::Idle === $thread->status) {
                    $outcome = $this->t3->send($thread->id, self::RESUBMIT, $schema, self::RESUBMIT_LIMIT);
                    if (OutcomeKind::UsageLimit !== $outcome->kind) {
                        return $outcome;
                    }
                } elseif ($thread->status->isWorking()) {
                    if ($now >= (new \DateTimeImmutable((string) $this->jobs->get($jobId)['started_at']))->getTimestamp() + $timeLimit + $paused) {
                        return new Outcome(OutcomeKind::TimedOut, $thread->id, message: 'The agent was still working when its time was up.');
                    }
                } elseif (ThreadStatus::Interrupted !== $thread->status || $now - $since >= self::GRACE) {
                    return new Outcome(OutcomeKind::Failed, $thread->id, message: trim(\sprintf('The thread is %s. %s %s', str_replace('_', ' ', $thread->status->value), $thread->error, $thread->link)));
                }
            }
            $this->clock->sleep(null === $limit ? self::POLL : self::LIMIT_POLL);
            try {
                $thread = $this->t3->show($thread->id);
                $errors = 0;
            } catch (T3Exception $e) {
                if (++$errors >= self::MAX_ERRORS) {
                    throw $e;
                }
            }
        }
    }

    private function limit(Thread $thread): ?UsageLimit
    {
        return ThreadStatus::Failed === $thread->status
            ? UsageLimit::in($thread->error, $thread->updatedAt ?? $this->clock->now())
            : null;
    }

    /**
     * Notes a new limit, and returns when to stop waiting for it.
     */
    private function pause(Ticket $ticket, int $jobId, Thread $thread, UsageLimit $limit): int
    {
        $job = $this->jobs->get($jobId);
        // A run fails only once, so another run means another limit.
        if (null === $job['limited_at'] || $job['limited_run'] !== $thread->runs) {
            $resetsAt = $thread->snoozedUntil ?? $limit->resetsAt;
            $this->unpause($jobId);
            $this->jobs->pause($jobId, $thread->runs, $this->clock->now(), $resetsAt);
            $this->events->dispatch(new AgentPaused($ticket, $resetsAt));
            $job = $this->jobs->get($jobId);
        }
        $resets = null === $job['limit_resets_at']
            ? (new \DateTimeImmutable((string) $job['limited_at']))->getTimestamp() + self::UNKNOWN_RESET
            : (new \DateTimeImmutable((string) $job['limit_resets_at']))->getTimestamp();

        return $resets + self::LIMIT_GRACE;
    }

    /**
     * Notes that the agent is not limited any more, and returns how many seconds this job has waited in total.
     */
    private function unpause(int $jobId): int
    {
        $job = $this->jobs->get($jobId);
        $paused = (int) $job['paused_seconds'];
        if (null !== $job['limited_at']) {
            $paused += $this->clock->now()->getTimestamp() - (new \DateTimeImmutable((string) $job['limited_at']))->getTimestamp();
            $this->jobs->unpause($jobId, $paused);
        }

        return $paused;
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
        return match ($step) {
            AgentStep::Review => $ticket->reviewBranch($attempt),
            AgentStep::Epics, AgentStep::Tickets, AgentStep::Report => $ticket->planningBranch($step, $attempt),
            default => $ticket->branch(),
        };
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
     * The steps about the whole project and those that fix something use the build step's agent unless they have their own.
     */
    private function setting(Ticket $ticket, AgentStep $step): StepSetting
    {
        $setting = $this->settings->find($ticket->projectId, $step);
        if (null === $setting && $step->followsBuild()) {
            $setting = $this->settings->find($ticket->projectId, AgentStep::Build);
            $limit = $this->settings->timeLimit($ticket->projectId, $step);
            if (null !== $setting && null !== $limit) {
                $setting = new StepSetting($setting->agent, $limit);
            }
        }

        return $setting ?? throw new CannotContinue(\sprintf('Choose an agent for the %s step first.', str_replace('_', ' ', $step->value)));
    }

    private function open(Ticket $ticket, AgentStep $step, int $attempt, ?string $commit, string $prompt, StepSetting $setting, ?string $thread = null, ?int $runs = null, ?int $epic = null): int
    {
        $agent = $setting->agent;

        return $this->jobs->start($ticket->id, $step->value, $attempt, $prompt, $agent->agent, $agent->model, $agent->effort(), $commit, $thread, $runs, $epic);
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
