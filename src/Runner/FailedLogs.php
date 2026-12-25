<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\Checks;
use App\GitHub\GitHub;
use App\GitHub\Repository;

/**
 * Reads the logs of the checks that failed, short enough for a prompt.
 */
final readonly class FailedLogs
{
    /** For all the logs in one prompt together. */
    private const int MAX_LOG = 40_000;

    public function __construct(private GitHub $gitHub)
    {
    }

    public function of(Repository $repository, Checks $checks): string
    {
        $each = intdiv(self::MAX_LOG, max(1, \count($checks->failed)));
        $logs = [];
        foreach ($checks->failed as $check) {
            $log = $this->gitHub->log($repository, $check);
            $logs[] = \sprintf("## %s\n\n%s\n\n%s", $check->name, $check->url, null === $log
                ? 'This check has no log that the app can read. Follow the link if you can.'
                : self::shorten($log, $each));
        }

        return implode("\n\n", $logs);
    }

    /**
     * Keeps the end of the part that failed, which is where the reason usually is.
     */
    public static function shorten(string $log, int $limit): string
    {
        // GitHub puts a time in front of every line, and cleans up after the step that failed.
        $log = preg_replace('/^\x{FEFF}?\d{4}-\d\d-\d\dT[\d:.]+Z /mu', '', $log) ?? $log;
        $error = strrpos($log, '##[error]');
        if (false !== $error) {
            $end = strpos($log, "\n", $error);
            $log = false === $end ? $log : substr($log, 0, $end);
        }
        $log = trim($log);
        if (\strlen($log) <= $limit) {
            return $log;
        }
        $kept = mb_strcut($log, \strlen($log) - $limit, null, 'UTF-8');
        $line = strpos($kept, "\n");

        return \sprintf("[The first part of this log was left out. This is the last %d KB.]\n", intdiv($limit, 1000)).(false === $line ? $kept : substr($kept, $line + 1));
    }
}
