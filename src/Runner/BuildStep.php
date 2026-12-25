<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\GitHub\Issue;
use App\GitHub\PullRequest;
use App\GitHub\PullRequestState;
use App\Storage\JobStore;
use App\Storage\StepSettingStore;
use App\T3\OutcomeKind;
use App\T3\T3;
use App\Ticket\TicketEvent;

/**
 * Has an agent build the ticket in a new worktree, then checks on GitHub that the PR is really there.
 */
final readonly class BuildStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['pr', 'summary', 'undone'],
        'properties' => [
            'pr' => ['type' => 'integer', 'description' => 'The number of the PR you opened, or 0 if you did not open one.'],
            'summary' => ['type' => 'string', 'description' => 'What changed, in a few sentences.'],
            'undone' => ['type' => 'string', 'description' => 'Anything the ticket asks for that is not done, and why. Empty if nothing.'],
        ],
    ];

    public function __construct(
        private GitHub $gitHub,
        private T3 $t3,
        private Git $git,
        private JobStore $jobs,
        private StepSettingStore $settings,
    ) {
    }

    public function begin(Ticket $ticket): Happening
    {
        $issue = $this->gitHub->issue($ticket->repository, $ticket->number);
        if (!$issue->isOpen) {
            throw new CannotContinue(\sprintf('Issue #%d is closed on GitHub.', $ticket->number));
        }
        if ([] !== $issue->openBlockers) {
            throw new CannotContinue(\sprintf('Issue #%d is blocked by #%s.', $ticket->number, implode(', #', $issue->openBlockers)));
        }

        return new Happening(TicketEvent::Started);
    }

    public function build(Ticket $ticket): Happening
    {
        // An earlier run may have got this far before it stopped.
        $pr = $this->openPullRequest($ticket);
        if (null !== $pr) {
            return new Happening(TicketEvent::PrOpened, $pr->url, $pr->number);
        }

        $setting = $this->settings->find($ticket->projectId, AgentStep::Build)
            ?? throw new CannotContinue('Choose an agent for the build step first.');
        $issue = $this->gitHub->issue($ticket->repository, $ticket->number);
        $base = $this->git->latest($ticket->folder, $this->gitHub->defaultBranch($ticket->repository));

        $prompt = self::prompt($ticket, $issue);
        $agent = $setting->agent;
        $job = $this->jobs->start($ticket->id, AgentStep::Build->value, 1, $prompt, $agent->agent, $agent->model, $agent->effort());
        $outcome = $this->t3->start($ticket->folder, \sprintf('#%d %s (job %d)', $ticket->number, $issue->title, $job), $prompt, $agent, $base, $ticket->branch(), self::RESULT, $setting->timeLimit);
        if (null !== $outcome->threadId) {
            $this->jobs->useThread($job, $outcome->threadId);
        }
        $this->jobs->finish($job, $outcome->kind->value, $outcome->result ?? ['message' => $outcome->message]);

        return match ($outcome->kind) {
            // What the agent says about its PR does not count. What GitHub says does.
            OutcomeKind::Completed, OutcomeKind::BadResult => $this->confirm($ticket, $outcome->threadId),
            OutcomeKind::AskedQuestion => new Happening(TicketEvent::AgentAskedQuestion, $outcome->message, buildThread: $outcome->threadId),
            OutcomeKind::TimedOut => new Happening(TicketEvent::AgentTimedOut, $outcome->message, buildThread: $outcome->threadId),
            OutcomeKind::Failed => new Happening(TicketEvent::AgentFailed, $outcome->message, buildThread: $outcome->threadId),
            OutcomeKind::Refused, OutcomeKind::Unknown => throw new CannotContinue('T3 did not confirm the build: '.$outcome->message),
        };
    }

    private function confirm(Ticket $ticket, ?string $thread): Happening
    {
        $pr = $this->openPullRequest($ticket);

        return null === $pr
            ? new Happening(TicketEvent::PrMissing, \sprintf('The agent finished, but GitHub has no open PR for the branch "%s".', $ticket->branch()), buildThread: $thread)
            : new Happening(TicketEvent::PrOpened, $pr->url, $pr->number, $thread);
    }

    private function openPullRequest(Ticket $ticket): ?PullRequest
    {
        $pr = $this->gitHub->pullRequestFor($ticket->repository, $ticket->branch());

        return PullRequestState::Open === $pr?->state ? $pr : null;
    }

    private static function prompt(Ticket $ticket, Issue $issue): string
    {
        return <<<PROMPT
            Do GitHub issue #{$ticket->number} in {$ticket->repository->name}. Do not start any other ticket.

            You are in a new worktree on the branch {$ticket->branch()}. Stay on it. Follow the repository's own instructions, and run its tests before you finish.

            When the work is done, push this branch and open one PR against the default branch, with "Closes #{$ticket->number}" in its description. Do not merge it.

            Nobody is watching, so make reasonable decisions yourself. If something in the ticket cannot be done here, leave it out and report it as undone.

            # {$issue->title}

            {$issue->body}
            PROMPT;
    }
}
