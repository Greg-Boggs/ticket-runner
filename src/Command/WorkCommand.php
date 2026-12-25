<?php

declare(strict_types=1);

namespace App\Command;

use App\Runner\CannotContinue;
use App\Runner\RunnerLock;
use App\Runner\Worker;
use App\Storage\GoStore;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('work', 'Work on every project where you pressed Go. "serve" starts this for you')]
final readonly class WorkCommand
{
    public function __construct(
        private Worker $worker,
        private RunnerLock $lock,
        private GoStore $store,
        private ClockInterface $clock,
        private Progress $progress,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('Stop when there is nothing left to do, instead of waiting for you to press Go')] bool $once = false): int
    {
        try {
            $this->lock->acquire();
        } catch (CannotContinue $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        // A plain death would leave a "t3" or "gh" command running. An exit stops it on the way out.
        pcntl_async_signals(true);
        foreach ([\SIGINT, \SIGTERM, \SIGHUP] as $signal) {
            pcntl_signal($signal, static fn () => exit(0));
        }
        $this->store->nobodyIsBusy();
        $onChange = $this->progress->to($io);
        while (true) {
            if (!$this->worker->work($onChange, $io->error(...))) {
                if ($once) {
                    $this->lock->release();

                    return Command::SUCCESS;
                }
                $this->clock->sleep(1);
            }
        }
    }
}
