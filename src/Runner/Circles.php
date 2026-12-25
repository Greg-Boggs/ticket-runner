<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * Finds tickets that block each other, so that none of them could ever start.
 */
final class Circles
{
    /**
     * @param array<int, list<int>> $blockers the tickets that block each ticket
     *
     * @return list<non-empty-list<int>> each circle in the order of who is blocked by whom
     */
    public static function find(array $blockers): array
    {
        $circles = [];
        $covered = [];
        foreach (array_keys($blockers) as $start) {
            if (isset($covered[$start])) {
                continue;
            }
            // The shortest way back to where we started.
            $ways = [[$start]];
            $seen = [];
            while (null !== $way = array_shift($ways)) {
                foreach ($blockers[end($way)] ?? [] as $blocker) {
                    if ($blocker === $start) {
                        $circles[] = [$start, ...\array_slice($way, 1)];
                        $covered += array_fill_keys($way, true);
                        break 2;
                    }
                    if (!isset($seen[$blocker])) {
                        $seen[$blocker] = true;
                        $ways[] = [...$way, $blocker];
                    }
                }
            }
        }

        return $circles;
    }
}
