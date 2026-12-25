<?php

declare(strict_types=1);

namespace App\Command;

use App\Storage\Database;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('serve', 'Show the pages in your browser, and work when you press Go. This is what runs if you give no command')]
final readonly class ServeCommand
{
    private const int PORT = 47800;

    public function __construct(
        private RunningCopy $copy,
        private Database $database,
        #[Autowire('%kernel.project_dir%/public')]
        private string $public,
        #[Autowire('%kernel.project_dir%/bin/console')]
        private string $console,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('The port to use. Without this, it is 47800 or the next one that is free')] ?int $port = null): int
    {
        $stop = false;
        $onSignal = static function () use (&$stop): void {
            $stop = true;
        };
        pcntl_async_signals(true);
        foreach ([\SIGINT, \SIGTERM, \SIGHUP] as $signal) {
            pcntl_signal($signal, $onSignal);
        }

        if (!$this->copy->start()) {
            $address = $this->copy->address();
            $io->writeln(null === $address ? 'Ticket Runner is already starting.' : \sprintf('Ticket Runner is already running at %s', $address));

            return Command::SUCCESS;
        }
        $this->copy->stopLeftovers();
        try {
            // Better to say here what is wrong with your data than on every page.
            $this->database->prepare();
        } catch (\RuntimeException $e) {
            $this->copy->end();
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $free = $this->freePort($port);
        if (null === $free) {
            $this->copy->end();
            $io->error(null === $port
                ? \sprintf('Ports %d to %d are all in use. Choose another one with --port=<number>.', self::PORT, self::PORT + 9)
                : \sprintf('Port %d cannot be used. Another program may be using it. Choose another one, or leave out --port.', $port));

            return Command::FAILURE;
        }
        $address = 'http://127.0.0.1:'.$free;
        $this->copy->note($address);

        $said = '';
        $web = new KeptProcess($this->webServer($free), static function (string $text) use (&$said): void {
            $said = substr($said.$text, -2000);
        });
        // The runner has nothing to do with the web server, so closing the browser does not stop it.
        $runner = new KeptProcess([\PHP_BINARY, $this->console, 'work'], $io->write(...));

        $web->keep();
        // Notes the process at once. If this copy is killed now, the next one still finds it.
        $this->copy->note($address, $web->seen());
        while (!$stop && $web->isRunning() && !$this->answers($free)) {
            usleep(50_000);
        }
        if (!$stop && !$web->isRunning()) {
            $this->copy->end();
            $io->error('The web server does not start. '.trim($said));

            return Command::FAILURE;
        }
        if (!$stop) {
            $io->writeln(\sprintf('Ticket Runner is at %s', $address));
            $io->writeln('You can close the browser, and the work goes on. Press Ctrl+C here to stop.');
        }
        while (!$stop) {
            $webStarted = $web->keep();
            $runnerStarted = $runner->keep();
            if ($webStarted) {
                $io->writeln('The web server stopped, and was started again.');
            }
            if ($webStarted || $runnerStarted) {
                $this->copy->note($address, $web->seen() + $runner->seen());
            }
            usleep(200_000);
        }
        $runner->stop();
        $web->stop();
        $this->copy->end();

        return Command::SUCCESS;
    }

    /**
     * Anyone who can open the pages can see your code and press Go. So the address is not a choice.
     *
     * @return list<string>
     */
    private function webServer(int $port): array
    {
        // The built program has another web server than PHP does. Its settings are in packaging/php.ini.
        if (Program::isBuilt()) {
            return [\PHP_BINARY, 'php-server', '--listen', '127.0.0.1:'.$port, '--root', $this->public];
        }

        // Without the E, this server hides the environment, and the pages would read another data folder than the runner.
        // A long list of tickets is a form with many fields.
        return [\PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'max_input_vars=10000', '-S', '127.0.0.1:'.$port, '-t', $this->public];
    }

    private function freePort(?int $wanted): ?int
    {
        foreach (null === $wanted ? range(self::PORT, self::PORT + 9) : [$wanted] as $port) {
            $socket = $port > 0 && $port < 65536 ? @stream_socket_server('tcp://127.0.0.1:'.$port) : false;
            if (false !== $socket) {
                fclose($socket);

                return $port;
            }
        }

        return null;
    }

    private function answers(int $port): bool
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, timeout: 1);
        if (false === $socket) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
