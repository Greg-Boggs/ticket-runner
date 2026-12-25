<?php

declare(strict_types=1);

namespace App\Command;

use App\Git\GitException;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Runner\CannotContinue;
use App\Runner\RunnerLock;
use App\Runner\Ticket;
use App\Runner\TicketRunner;
use App\Storage\ProjectStore;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('ticket:run', 'Work on one ticket until it needs you')]
final readonly class TicketRunCommand
{
    public function __construct(
        private ProjectStore $projects,
        private GitHub $gitHub,
        private TicketRunner $runner,
        private RunnerLock $lock,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project number')] int $project,
        #[Argument('The issue number on GitHub')] int $issue,
    ): int {
        try {
            $this->lock->acquire();
            $id = $this->projects->findTicket($project, $issue);
            if (null === $id) {
                $found = $this->gitHub->issue($this->projects->repository($project), $issue);
                $id = $this->projects->addTicket($project, $issue, $found->title, $found->parent);
            }
            $ticket = $this->runner->run($id, function (Ticket $ticket) use ($io): void {
                $io->writeln(\sprintf('%s  #%d is %s', $this->clock->now()->format('H:i:s'), $ticket->number, str_replace('_', ' ', $ticket->progress->state->value)));
            });
        } catch (CannotContinue|GitHubException|GitException $e) {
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
        $io->success(\sprintf('#%d is %s. That is as far as the app can take it for now.', $ticket->number, str_replace('_', ' ', $ticket->progress->state->value)));

        return Command::SUCCESS;
    }
}
