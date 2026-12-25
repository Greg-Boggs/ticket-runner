<?php

declare(strict_types=1);

namespace App\T3;

/**
 * Recognises a usage limit from the text of a failed run, which is all that the t3 command passes on.
 */
final readonly class UsageLimit
{
    private const string LIMIT = '/\busage limit\b|\b(?:hit|reached) your\b[^.]{0,40}\blimit\b/iu';

    /** Codex names a time on the computer's own clock, with a date if it is not today. */
    private const string RESET = '/\b(?:try again|resets) at (?:([A-Z][a-z]{2}) (\d{1,2})(?:st|nd|rd|th)?,? (\d{4}),? )?(\d{1,2}:\d{2} ?[AP]M)/iu';

    private function __construct(public ?\DateTimeImmutable $resetsAt)
    {
    }

    /**
     * @param \DateTimeImmutable $failedAt when the run failed. The reset is the first such time after it
     */
    public static function in(string $message, \DateTimeImmutable $failedAt, ?\DateTimeZone $local = null): ?self
    {
        if (1 !== preg_match(self::LIMIT, $message)) {
            return null;
        }
        if (1 !== preg_match(self::RESET, $message, $match)) {
            return new self(null);
        }
        $here = $failedAt->setTimezone($local ?? self::local());
        $date = '' === $match[1] ? $here->format('Y-m-d') : \sprintf('%s %s %s', $match[2], $match[1], $match[3]);
        $resetsAt = date_create_immutable($date.' '.$match[4], $here->getTimezone());
        if (false === $resetsAt) {
            return new self(null);
        }
        // The text has no seconds, so a time in the same minute is still today.
        if ('' === $match[1] && $resetsAt->getTimestamp() < $here->getTimestamp() - 60) {
            $resetsAt = $resetsAt->modify('+1 day');
        }

        return new self($resetsAt);
    }

    /**
     * PHP uses UTC unless it is configured, so ask the system.
     */
    private static function local(): \DateTimeZone
    {
        $link = @readlink('/etc/localtime');
        $file = @file_get_contents('/etc/timezone');
        foreach ([getenv('TZ'), false === $link ? false : preg_replace('#^.*/zoneinfo/#', '', $link), $file] as $name) {
            if (false !== $name && null !== $name && \in_array(trim($name, ": \n"), \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                return new \DateTimeZone(trim($name, ": \n"));
            }
        }

        return new \DateTimeZone(date_default_timezone_get());
    }
}
