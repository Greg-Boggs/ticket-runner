<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

#[AsCommand('serve', 'Show the pages in your browser')]
final readonly class ServeCommand
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/public')]
        private string $public,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('The port to use')] int $port = 47800): int
    {
        // Anyone who can open the pages can see your code and, later, press Go. So the address is not a choice.
        // Without the E, this server hides the environment, and the pages would read another data folder than the runner.
        // A long list of tickets is a form with many fields.
        $process = new Process([\PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'max_input_vars=10000', '-S', '127.0.0.1:'.$port, '-t', $this->public], timeout: null);
        $io->writeln(\sprintf('Ticket Runner is at http://127.0.0.1:%d. Press Ctrl+C to stop.', $port));
        $process->run();
        // It only ends on its own if it could not start.
        $io->error(trim($process->getErrorOutput()) ?: 'The web server stopped.');

        return Command::FAILURE;
    }
}
