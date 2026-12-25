<?php

declare(strict_types=1);

namespace App\Tests\Runner;

use App\Runner\Circles;
use PHPUnit\Framework\TestCase;

final class CirclesTest extends TestCase
{
    public function testCircles(): void
    {
        self::assertSame([], Circles::find([1 => [2, 3], 2 => [3], 3 => [99]]), 'Two ways to the same blocker are not a circle.');
        self::assertSame([[1, 2]], Circles::find([1 => [2], 2 => [1]]));
        self::assertSame([[2, 3, 4]], Circles::find([1 => [2], 2 => [3], 3 => [4], 4 => [2]]), 'A ticket that waits for a circle is not part of it.');
        self::assertSame([[1, 2], [5, 6]], Circles::find([1 => [2], 2 => [1], 5 => [6], 6 => [5, 1]]));
    }
}
