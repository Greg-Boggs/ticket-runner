<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\Git;
use App\GitHub\GitHub;
use App\Prompt\PromptWriter;
use App\Storage\TicketStore;
use App\Ticket\TicketEvent;

/**
 * Asks an agent about the whole project, once its docs are merged or everything is.
 *
 * The agent only writes. The app makes the issues, so that a crash cannot make one twice. The job belongs to the
 * ticket for the docs, or else to the first ticket. That is where you find its chat.
 */
final readonly class Planner
{
    /** GitHub allows 256 characters. */
    private const int MAX_TITLE = 250;

    public function __construct(
        private GitHub $gitHub,
        private Git $git,
        private AgentWork $agents,
        private PromptWriter $prompts,
        private Worktrees $worktrees,
        private TicketStore $tickets,
    ) {
    }

    /**
     * @param array<string, mixed>                     $schema
     * @param array<string, string|callable(): string> $values what the step itself knows, by placeholder
     */
    public function ask(Ticket $docs, AgentStep $step, array $schema, array $values = [], ?int $epic = null): Work
    {
        $work = $this->agents->resume($docs, $step, $schema);
        if (null !== $work) {
            return $work;
        }
        if ($this->agents->isWorkingOn($docs)) {
            throw new CannotContinue(\sprintf('An agent is still working on #%d. Stop it in its chat, or wait until it is done.', $docs->number));
        }
        $base = $this->git->latest($docs->folder, $this->gitHub->defaultBranch($docs->repository));

        return $this->agents->start($docs, $step, $base, $this->prompts->write($docs, $step, $values), $schema, $epic);
    }

    /**
     * Notes that the step failed, so that the next try starts a new agent. Returns what to tell you.
     */
    public function failed(Ticket $docs, string $what, Happening $problem): string
    {
        $this->tickets->advance($docs, $docs->progress, new Happening($problem->event, $what.' '.trim($problem->detail)));

        return \sprintf('%s %s Go tries it again with a new agent. You can change its prompt on the Setup page.', $what, trim($problem->detail));
    }

    public static function unusable(string $why): Happening
    {
        return new Happening(TicketEvent::AgentFailed, $why);
    }

    public function done(Ticket $docs): void
    {
        $this->worktrees->remove($docs);
    }

    /**
     * Null if there is no title.
     */
    public static function title(mixed $title): ?string
    {
        return \is_string($title) && '' !== trim($title) ? mb_strimwidth(trim($title), 0, self::MAX_TITLE, '…') : null;
    }
}
