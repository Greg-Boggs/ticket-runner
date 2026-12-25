<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Process\Process;

/**
 * A process that is started again when it dies.
 */
final class KeptProcess
{
    private const int PAUSE = 10;

    private readonly Process $process;
    private int $startedAt = 0;

    /**
     * @param list<string>           $command
     * @param \Closure(string): void $onOutput
     */
    public function __construct(private readonly array $command, private readonly \Closure $onOutput)
    {
        $this->process = new Process($command, timeout: null);
        // It can run for weeks, so do not collect what it says.
        $this->process->disableOutput();
    }

    /**
     * Start it if it is not running. One that keeps dying waits a little between its starts.
     */
    public function keep(): bool
    {
        if ($this->isRunning() || time() < $this->startedAt + self::PAUSE) {
            return false;
        }
        $this->startedAt = time();
        $this->process->start(function (string $type, string $text): void {
            ($this->onOutput)($text);
        });

        return true;
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function stop(): void
    {
        $this->process->stop(5);
    }

    /**
     * @return array<int, string> its number and its command, as the system shows them
     */
    public function seen(): array
    {
        $pid = $this->process->getPid();

        return null === $pid ? [] : [$pid => implode("\0", $this->command)];
    }
}
