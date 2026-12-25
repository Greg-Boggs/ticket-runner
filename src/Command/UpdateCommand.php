<?php

declare(strict_types=1);

namespace App\Command;

use App\Runner\RunnerLock;
use App\Storage\Database;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hands over to the install script, which replaces this program only once the new one works with your data.
 */
#[AsCommand('update', 'Update Ticket Runner to the latest version, and keep your data')]
final readonly class UpdateCommand
{
    public function __construct(
        private RunnerLock $runner,
        private Database $database,
        #[Autowire('%kernel.project_dir%/install.sh')]
        private string $script,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('A version such as v0.2.0. Without this, it is the latest')] ?string $version = null): int
    {
        // An agent may be at work. It is safest to change versions between two steps.
        if ($this->runner->isHeld() && [] !== $this->database->select('SELECT 1 FROM project WHERE busy = 1')) {
            $io->error('Ticket Runner is in the middle of a step. Press Pause, and wait until the step is finished. Then stop Ticket Runner, and run this again.');

            return Command::FAILURE;
        }
        if (!Program::isBuilt()) {
            $io->error('This runs from its source code. Update it with Git.');

            return Command::FAILURE;
        }
        if ('ticket-runner' !== basename(\PHP_BINARY)) {
            $io->error('The program has another name than "ticket-runner", so it cannot be updated in its place. Download the new one instead.');

            return Command::FAILURE;
        }
        // The script takes the place of this process, because it removes the files that this one runs from.
        pcntl_exec('/bin/sh', [$this->script, ...(null === $version ? [] : ['--version', $version])], ['TICKET_RUNNER_BIN' => \dirname(\PHP_BINARY)] + getenv());
        $io->error('The install script does not start.');

        return Command::FAILURE;
    }
}
