<?php

declare(strict_types=1);

namespace App\Command;

use App\Git\GitException;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Runner\AgentPaused;
use App\Runner\CannotContinue;
use App\Runner\RunnerLock;
use App\Runner\Ticket;
use App\Runner\TicketRunner;
use App\Storage\ProjectStore;
use App\T3\T3Exception;
use App\Ticket\TicketState;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[AsCommand('ticket:run', 'Work on one ticket until it needs you')]
final readonly class TicketRunCommand
{
    public function __construct(
        private ProjectStore $projects,
        private GitHub $gitHub,
        private TicketRunner $runner,
        private RunnerLock $lock,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project number')] int $project,
        #[Argument('The issue number on GitHub')] int $issue,
        #[Option('Merge the PR if it is ready for you')] bool $merge = false,
    ): int {
        $this->events->addListener(AgentPaused::class, function (AgentPaused $pause) use ($io): void {
            $now = $this->clock->now();
            $io->writeln(\sprintf(
                '%s  #%d is waiting for a usage limit%s',
                $now->format('H:i:s'),
                $pause->ticket->number,
                null === $pause->resetsAt ? '' : ' until '.$pause->resetsAt->setTimezone($now->getTimezone())->format('D H:i'),
            ));
        });
        try {
            $this->lock->acquire();
            $id = $this->projects->findTicket($project, $issue);
            if (null === $id) {
                $found = $this->gitHub->issue($this->projects->repository($project), $issue);
                $id = $this->projects->addTicket($project, $issue, $found->title, $found->parent);
            }
            $ticket = $this->runner->run($id, function (Ticket $ticket) use ($io): void {
                $io->writeln(\sprintf('%s  #%d is %s', $this->clock->now()->format('H:i:s'), $ticket->number, str_replace('_', ' ', $ticket->progress->state->value)));
            }, $merge);
        } catch (CannotContinue|GitHubException|GitException|T3Exception $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->lock->release();
        }

        $reason = $ticket->progress->stuckReason;
        if (null !== $reason) {
            $io->warning(\sprintf('#%d is stuck: %s.', $ticket->number, str_replace('_', ' ', $reason->value)));

            return Command::FAILURE;
        }
        $io->success(match ($ticket->progress->state) {
            TicketState::ReadyForYou => \sprintf('#%d is ready for you. Look at PR #%d, then run this again with --merge.', $ticket->number, $ticket->prNumber ?? 0),
            default => \sprintf('#%d is %s.', $ticket->number, str_replace('_', ' ', $ticket->progress->state->value)),
        });

        return Command::SUCCESS;
    }
}
