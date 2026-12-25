<?php

declare(strict_types=1);

namespace App\Tests\T3;

use App\T3\UsageLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UsageLimitTest extends TestCase
{
    private const string CODEX = 'You’ve hit your usage limit. Upgrade to Pro (https://chatgpt.com/explore/pro), visit https://chatgpt.com/settings/usage to purchase more credits or try again at %s.';

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function limits(): iterable
    {
        // The first is a real case. T3 stored its reset as 2026-12-24T00:30:43Z.
        yield 'Codex, later today' => [\sprintf(self::CODEX, '4:30 PM'), '2026-12-23T21:38:06Z', '2026-12-24T00:30:00Z'];
        yield 'Codex, after midnight' => [\sprintf(self::CODEX, '1:15 AM'), '2026-12-24T06:00:00Z', '2026-12-24T09:15:00Z'];
        yield 'Codex, this very minute' => [\sprintf(self::CODEX, '4:30 PM'), '2026-12-24T00:30:20Z', '2026-12-24T00:30:00Z'];
        yield 'Codex, another day' => [\sprintf(self::CODEX, 'Dec 28th, 2026 4:30 PM'), '2026-12-23T21:38:06Z', '2026-12-29T00:30:00Z'];
        yield 'Claude' => ['Claude usage limit reached. Send the message again once the limit resets.', '2026-12-23T21:38:06Z', null];
    }

    #[DataProvider('limits')]
    public function testALimitIsRecognised(string $message, string $failedAt, ?string $resetsAt): void
    {
        $limit = UsageLimit::in($message, new \DateTimeImmutable($failedAt), new \DateTimeZone('America/Los_Angeles'));

        self::assertNotNull($limit);
        self::assertSame($resetsAt, $limit->resetsAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
    }

    public function testOtherFailuresAreNotLimits(): void
    {
        foreach (['', 'The connection was lost.', 'Rate limit reached for the registry. Try again at 4:30 PM.', 'The time limit passed.'] as $message) {
            self::assertNull(UsageLimit::in($message, new \DateTimeImmutable()), $message);
        }
    }
}
