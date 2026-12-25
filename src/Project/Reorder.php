<?php

declare(strict_types=1);

namespace App\Project;

use App\Storage\Database;
use App\Storage\ProjectStore;
use App\Storage\TicketStore;
use App\Ticket\TicketState;

/**
 * Moves a waiting ticket within its epic. Every other ticket that has started or is over stays where it is.
 *
 * It goes by the blockers that GitHub named last time. The queue asks again before it starts a ticket.
 */
final readonly class Reorder
{
    public function __construct(private Database $database, private ProjectStore $projects, private TicketStore $tickets)
    {
    }

    /**
     * @param int $before the waiting ticket that it goes in front of, or 0 for the end
     */
    public function move(int $projectId, int $number, int $before): void
    {
        $this->database->transaction(function () use ($projectId, $number, $before): void {
            $rows = $this->projects->tickets($projectId);
            $ticket = array_find($rows, static fn (array $row): bool => $number === $row['number']);
            if (null === $ticket || !self::isWaiting($ticket)) {
                throw new CannotMove(\sprintf('#%d cannot be moved, because it is not waiting any more.', $number));
            }
            if ($before === $number) {
                return;
            }

            $epic = array_values(array_filter($rows, static fn (array $row): bool => $row['epic_number'] === $ticket['epic_number']));
            $waiting = array_values(array_filter($epic, static fn (array $row): bool => self::isWaiting($row) && $number !== $row['number']));
            $at = 0 === $before ? \count($waiting) : array_find_key($waiting, static fn (array $row): bool => $before === $row['number']);
            if (null === $at) {
                throw new CannotMove(\sprintf('#%d was not moved, because #%d is not waiting in the same epic any more.', $number, $before));
            }
            array_splice($waiting, $at, 0, [$ticket]);

            // The waiting tickets share out the places that they already had.
            $after = array_map(static function (array $row) use (&$waiting): array {
                return self::isWaiting($row) ? array_shift($waiting) ?? $row : $row;
            }, $epic);
            $known = self::early($epic);
            foreach (self::early($after) as $key => [$blocked, $blocker]) {
                // GitHub may already have had them the wrong way round. Only a move that makes it so is refused.
                if (!isset($known[$key])) {
                    throw new CannotMove($blocked === $number ? \sprintf('#%d was not moved, because it is blocked by #%d and cannot go ahead of it.', $number, $blocker) : \sprintf('#%d was not moved, because it blocks #%d and cannot go after it.', $number, $blocked));
                }
            }
            $this->tickets->place(array_combine(
                array_map(static fn (array $row): int => (int) $row['id'], $after),
                array_map(static fn (array $row): int => (int) $row['position'], $epic),
            ));
        });
    }

    /**
     * The tickets that come before something that blocks them.
     *
     * @param list<array<string, scalar|null>> $rows
     *
     * @return array<string, array{int, int}> the blocked ticket and its blocker
     */
    private static function early(array $rows): array
    {
        $early = [];
        foreach ($rows as $at => $row) {
            $blockers = (array) json_decode((string) $row['blocked_by'], true);
            foreach (\array_slice($rows, $at + 1) as $later) {
                if (TicketState::Done->value !== $later['state'] && \in_array('#'.$later['number'], $blockers, true)) {
                    $early[$row['number'].' '.$later['number']] = [(int) $row['number'], (int) $later['number']];
                }
            }
        }

        return $early;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function isWaiting(array $row): bool
    {
        return TicketState::Waiting->value === $row['state'];
    }
}
