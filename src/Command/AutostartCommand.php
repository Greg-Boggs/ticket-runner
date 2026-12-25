<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Uses systemd, which nearly every Linux desktop has. install.sh removes the same file.
 */
#[AsCommand('autostart', 'Start Ticket Runner each time you log in, or stop doing that')]
final readonly class AutostartCommand
{
    private const string UNIT = 'ticket-runner.service';

    /** A service starts without the settings of your terminal, and has to find t3 and gh. */
    private const array KEPT = ['PATH', 'TICKET_RUNNER_DATA', 'T3CODE_HOME', 'T3_COMMAND', 'GH_COMMAND', 'XDG_DATA_HOME', 'GH_CONFIG_DIR'];

    public function __construct(
        #[Autowire('%env(default::TICKET_RUNNER_PROGRAM)%')]
        private ?string $program = null,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('"on" or "off". Without this, it says which it is', suggestedValues: ['on', 'off'])] ?string $state = null): int
    {
        $file = $this->file();
        if (null === $state) {
            $io->writeln(is_file($file) ? 'Ticket Runner starts when you log in.' : 'Ticket Runner does not start when you log in.');

            return Command::SUCCESS;
        }
        try {
            match ($state) {
                'on' => $this->on($file),
                'off' => $this->off($file),
                default => throw new \RuntimeException('Say "on" or "off".'),
            };
        } catch (\RuntimeException|ProcessException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->writeln('on' === $state
            ? ['Ticket Runner starts the next time you log in. To see its address then, run: ticket-runner', 'It finds t3 and gh where they are now. If you move them, run this again.']
            : 'Ticket Runner does not start any more when you log in. If it is running now, it goes on until you log out.');

        return Command::SUCCESS;
    }

    private function on(string $file): void
    {
        $program = $this->program ?: (Program::isBuilt() ? \PHP_BINARY : null)
            ?? throw new \RuntimeException('Only the installed program can start when you log in.');
        $environment = '';
        foreach (self::KEPT as $name) {
            $value = getenv($name);
            if (false !== $value && '' !== $value) {
                $environment .= 'Environment='.self::quote($name.'='.$value)."\n";
            }
        }
        $folder = \dirname($file);
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException(\sprintf('Cannot create the folder "%s".', $folder));
        }
        $command = str_replace('$', '$$', self::quote($program));
        $unit = <<<UNIT
            # Made by "ticket-runner autostart on". To remove it, run "ticket-runner autostart off".
            [Unit]
            Description=Ticket Runner

            [Service]
            ExecStart={$command} serve
            Restart=on-failure
            RestartSec=10
            {$environment}
            [Install]
            WantedBy=default.target

            UNIT;
        if (false === @file_put_contents($file, $unit)) {
            throw new \RuntimeException(\sprintf('Cannot write "%s".', $file));
        }
        // Whoever can write to it chooses what runs when you log in.
        chmod($file, 0600);
        try {
            self::systemctl('daemon-reload');
            self::systemctl('enable', self::UNIT);
        } catch (\RuntimeException|ProcessException $e) {
            unlink($file);
            throw new \RuntimeException('This needs systemd, and it did not work here. '.$e->getMessage(), previous: $e);
        }
    }

    private function off(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        // Without --now, because this can be the copy that is working on a ticket.
        self::systemctl('disable', self::UNIT);
        unlink($file);
        self::systemctl('daemon-reload');
    }

    private function file(): string
    {
        $config = getenv('XDG_CONFIG_HOME') ?: getenv('HOME').'/.config';

        return $config.'/systemd/user/'.self::UNIT;
    }

    /**
     * Systemd gives a meaning to these characters.
     */
    private static function quote(string $text): string
    {
        return '"'.strtr($text, ['\\' => '\\\\', '"' => '\\"', '%' => '%%', "\n" => '\\n']).'"';
    }

    private static function systemctl(string ...$arguments): void
    {
        $process = new Process(['systemctl', '--user', ...array_values($arguments)], timeout: 30);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'systemctl failed.');
        }
    }
}
