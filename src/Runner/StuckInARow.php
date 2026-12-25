<?php

declare(strict_types=1);

namespace App\Runner;

use App\Ticket\TicketEvent;
use App\Ticket\TicketState;

/**
 * Three stuck tickets in a row mean that something is wrong with the project, so the queue waits for you.
 */
final class StuckInARow
{
    private const int LIMIT = 3;

    /**
     * Follows the history of a project. A merge starts the count again, and a ticket that you decide on no longer counts.
     * Once there are three, the queue waits until you have decided on all of them.
     *
     * @param list<array<string, scalar|null>> $history oldest first
     *
     * @return list<int> the tickets that you have to decide on before the queue may go on
     */
    public static function find(array $history): array
    {
        $stuck = [];
        $paused = false;
        foreach ($history as $row) {
            $number = (int) $row['number'];
            if (TicketEvent::Merged->value === $row['event']) {
                $stuck = [];
            } elseif (TicketState::Stuck->value === $row['state']) {
                $stuck[$number] = $number;
            } elseif (\in_array($row['event'], [TicketEvent::YouRetried->value, TicketEvent::YouSentNotes->value, TicketEvent::YouSkipped->value, TicketEvent::YouFinishedByHand->value], true)) {
                unset($stuck[$number]);
            }
            $paused = [] !== $stuck && ($paused || \count($stuck) >= self::LIMIT);
        }

        return $paused ? array_values($stuck) : [];
    }
}
