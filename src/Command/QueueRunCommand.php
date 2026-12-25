<?php

declare(strict_types=1);

namespace App\Command;

use App\Git\GitException;
use App\GitHub\GitHubException;
use App\Go\FixedOrders;
use App\Go\StopAt;
use App\Runner\CannotContinue;
use App\Runner\QueueEndReason;
use App\Runner\QueueRunner;
use App\Runner\RunnerLock;
use App\T3\T3Exception;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('queue:run', 'Work through the tickets of a project until it needs you')]
final readonly class QueueRunCommand
{
    public function __construct(
        private QueueRunner $queue,
        private RunnerLock $lock,
        private Progress $progress,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project number')] int $project,
        #[Option('Merge each PR once it passes its tests and review, without waiting for you')] bool $merge = false,
    ): int {
        try {
            $this->lock->acquire();
            $end = $this->queue->run($project, $this->progress->to($io), new FixedOrders($merge ? StopAt::Project : StopAt::Pr));
        } catch (CannotContinue|GitHubException|GitException|T3Exception $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->lock->release();
        }

        switch ($end->reason) {
            case QueueEndReason::Finished:
                $io->success('Every chosen ticket is done.');

                return Command::SUCCESS;
            case QueueEndReason::PlanningComplete:
            case QueueEndReason::EpicComplete:
            case QueueEndReason::Paused:
                return Command::SUCCESS;
            case QueueEndReason::ReadyForYou:
                $io->success(\sprintf('#%d is ready for you. Look at PR #%d, then merge it with: ticket:run %d %1$d --merge', $end->ticket->number ?? 0, $end->ticket->prNumber ?? 0, $project));

                return Command::SUCCESS;
            case QueueEndReason::TooManyStuck:
                $io->warning(['Three tickets in a row got stuck. Decide on each of them on its page before you run the queue again.', ...$end->problems]);

                return Command::FAILURE;
            case QueueEndReason::Blocked:
                $io->warning(['None of the tickets that are left can start.', ...$end->problems]);

                return Command::FAILURE;
        }
    }
}
