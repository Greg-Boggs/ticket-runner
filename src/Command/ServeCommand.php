<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

#[AsCommand('serve', 'Show the pages in your browser, and work when you press Go')]
final readonly class ServeCommand
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/public')]
        private string $public,
        #[Autowire('%kernel.project_dir%/bin/console')]
        private string $console,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('The port to use')] int $port = 47800): int
    {
        // Anyone who can open the pages can see your code and press Go. So the address is not a choice.
        // Without the E, this server hides the environment, and the pages would read another data folder than the runner.
        // A long list of tickets is a form with many fields.
        $web = new Process([\PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'max_input_vars=10000', '-S', '127.0.0.1:'.$port, '-t', $this->public], timeout: null);
        // The runner has nothing to do with the web server, so closing the browser does not stop it.
        $runner = new Process([\PHP_BINARY, $this->console, 'work'], timeout: null);
        $stop = false;
        $onSignal = static function () use (&$stop): void {
            $stop = true;
        };
        pcntl_async_signals(true);
        pcntl_signal(\SIGINT, $onSignal);
        pcntl_signal(\SIGTERM, $onSignal);

        $web->start();
        $io->writeln(\sprintf('Ticket Runner is at http://127.0.0.1:%d. Press Ctrl+C to stop.', $port));
        $startAt = 0;
        while (!$stop && $web->isRunning()) {
            if (!$runner->isRunning() && time() >= $startAt) {
                // If it dies, it picks up where it was. The pause keeps it from starting over and over.
                $startAt = time() + 10;
                $runner->start(static function (string $type, string $text) use ($io): void {
                    $io->write($text);
                });
            }
            usleep(200_000);
        }
        $runner->stop(3);
        $web->stop(3);
        if ($stop) {
            return Command::SUCCESS;
        }
        // The web server only ends on its own if it could not start.
        $io->error(trim($web->getErrorOutput()) ?: 'The web server stopped.');

        return Command::FAILURE;
    }
}
