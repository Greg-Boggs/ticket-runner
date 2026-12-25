<?php

declare(strict_types=1);

namespace App\Runner;

use App\Storage\DataFolder;

/**
 * Lets one runner at a time work on a data folder. The system releases it if the runner dies.
 */
final class RunnerLock
{
    /** @var resource|null */
    private $file;

    public function __construct(private readonly DataFolder $folder)
    {
    }

    public function acquire(): void
    {
        $folder = $this->folder->path();
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new CannotContinue(\sprintf('Cannot create the data folder "%s".', $folder));
        }
        // The "e" keeps the lock out of the commands the app runs. If the app dies, those can live on for hours.
        $file = fopen($folder.'/runner.lock', 'ce');
        // A page that looks at the lock holds it for an instant, so one refusal is not enough.
        for ($try = 1; false !== $file && !flock($file, \LOCK_EX | \LOCK_NB); ++$try) {
            if ($try >= 5) {
                $file = false;
                break;
            }
            usleep(20_000);
        }
        if (false === $file) {
            throw new CannotContinue('Another runner is already working. Only one can run at a time.');
        }
        $this->file = $file;
    }

    /**
     * Whether a runner is working, in this process or another.
     */
    public function isHeld(): bool
    {
        $file = @fopen($this->folder->path().'/runner.lock', 're');

        // Closing the file lets go of the lock.
        return false !== $file && !flock($file, \LOCK_SH | \LOCK_NB);
    }

    public function release(): void
    {
        if (null !== $this->file) {
            fclose($this->file);
            $this->file = null;
        }
    }
}
