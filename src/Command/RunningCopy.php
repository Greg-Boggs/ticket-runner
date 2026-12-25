<?php

declare(strict_types=1);

namespace App\Command;

use App\Storage\DataFolder;

/**
 * Lets one copy of the app at a time run on a data folder, and tells others where it is.
 */
final class RunningCopy
{
    /** @var resource|null */
    private $file;

    public function __construct(private readonly DataFolder $folder)
    {
    }

    /**
     * Become the running copy. If there is one already, this returns false and changes nothing.
     */
    public function start(): bool
    {
        $folder = $this->folder->path();
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException(\sprintf('Cannot create the data folder "%s".', $folder));
        }
        // The "e" keeps the lock out of the processes the app starts, so it ends with this one.
        $file = @fopen($folder.'/serve.lock', 'c+e');
        if (false === $file) {
            throw new \RuntimeException(\sprintf('Cannot write to the data folder "%s".', $folder));
        }
        if (!flock($file, \LOCK_EX | \LOCK_NB)) {
            fclose($file);

            return false;
        }
        $this->file = $file;

        return true;
    }

    /**
     * Stop what a copy left behind that was killed before it could stop its own processes.
     */
    public function stopLeftovers(): void
    {
        $left = [];
        foreach ($this->read()['processes'] as $pid => $command) {
            // The number can belong to something else by now, so the whole command has to match.
            if (self::commandOf($pid) === $command) {
                posix_kill($pid, \SIGTERM);
                $left[$pid] = $command;
            }
        }
        for ($try = 0; $try < 50 && [] !== $left; ++$try) {
            usleep(100_000);
            $left = array_filter($left, static fn (string $command, int $pid): bool => self::commandOf($pid) === $command, \ARRAY_FILTER_USE_BOTH);
        }
        foreach (array_keys($left) as $pid) {
            posix_kill($pid, \SIGKILL);
        }
    }

    /**
     * @param array<int, string> $processes each process this copy started, with its command as the system shows it
     */
    public function note(string $address, array $processes = []): void
    {
        if (null === $this->file) {
            throw new \LogicException('Only the running copy can say where it is.');
        }
        ftruncate($this->file, 0);
        rewind($this->file);
        fwrite($this->file, json_encode(['address' => $address, 'processes' => $processes], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE));
        fflush($this->file);
    }

    /**
     * Where the running copy is, or null if it has not said so yet.
     */
    public function address(): ?string
    {
        return $this->read()['address'];
    }

    public function end(): void
    {
        if (null !== $this->file) {
            ftruncate($this->file, 0);
            fclose($this->file);
            $this->file = null;
        }
    }

    /**
     * The system only shows this on Linux. Elsewhere nothing matches, so nothing is stopped.
     */
    private static function commandOf(int $pid): ?string
    {
        $command = @file_get_contents('/proc/'.$pid.'/cmdline');

        return false === $command || '' === $command ? null : rtrim($command, "\0");
    }

    /**
     * @return array{address: ?string, processes: array<int, string>}
     */
    private function read(): array
    {
        $said = json_decode((string) @file_get_contents($this->folder->path().'/serve.lock'), true);
        $said = \is_array($said) ? $said : [];
        $processes = [];
        foreach (\is_array($said['processes'] ?? null) ? $said['processes'] : [] as $pid => $command) {
            if (\is_int($pid) && $pid > 1 && \is_string($command)) {
                $processes[$pid] = $command;
            }
        }

        return ['address' => \is_string($said['address'] ?? null) ? $said['address'] : null, 'processes' => $processes];
    }
}
