<?php

declare(strict_types=1);

namespace App\Tests\Runner;

use App\Runner\StuckInARow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StuckInARowTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function histories(): iterable
    {
        yield 'two' => ['1! 2!', []];
        yield 'three' => ['1! 2! 3!', [1, 2, 3]];
        yield 'a merge in between' => ['1! 2! 4merged 3!', []];
        yield 'three after a merge' => ['1! 4merged 2! 3! 5!', [2, 3, 5]];
        yield 'the same ticket three times' => ['1! 1you_retried 1! 1you_retried 1!', []];
        yield 'one decided' => ['1! 2! 3! 2you_skipped', [1, 3]];
        yield 'all decided' => ['1! 2! 3! 2you_skipped 1you_sent_notes 3you_finished_by_hand', []];
        yield 'all decided, then two more' => ['1! 2! 3! 2you_skipped 1you_retried 3you_retried 1! 3!', []];
        yield 'one decided before the third' => ['1! 2! 1you_skipped 3!', []];
        yield 'a PR in between is not a merge' => ['1! 2! 4pr_opened 3!', [1, 2, 3]];
    }

    /**
     * @param list<int> $undecided
     */
    #[DataProvider('histories')]
    public function testFind(string $history, array $undecided): void
    {
        $rows = [];
        foreach (explode(' ', $history) as $entry) {
            $what = substr($entry, 1);
            $rows[] = ['number' => (int) $entry[0], 'event' => '!' === $what ? 'agent_failed' : $what, 'state' => '!' === $what ? 'stuck' : 'other'];
        }
        self::assertSame($undecided, StuckInARow::find($rows));
    }
}
