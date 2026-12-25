<?php

declare(strict_types=1);

namespace App\Project;

/**
 * Turns what you typed into tickets: one for each item if you wrote a list, or else one for everything.
 */
final class Notes
{
    public const int MAX_LENGTH = 10000;
    private const int MAX_TITLE = 100;

    /**
     * Text above the list belongs to every item. Lines under an item belong to that item.
     *
     * @return list<array{title: string, body: string}>
     */
    public static function tickets(string $notes): array
    {
        $above = '';
        $items = [];
        foreach (preg_split('/\R/', trim($notes)) ?: [] as $line) {
            if (1 === preg_match('/^(?:[-*]|\d+[.)])\s+(?=\S)(.*)$/', $line, $item)) {
                $items[] = $item[1];
            } elseif ([] === $items) {
                $above .= $line."\n";
            } else {
                $items[\count($items) - 1] .= "\n".$line;
            }
        }
        $above = trim($above);
        if ([] === $items) {
            $items = [$above];
            $above = '';
        }

        return array_map(static fn (string $item): array => ['title' => self::title(trim($item)), 'body' => trim($above."\n\n".trim($item))], $items);
    }

    private static function title(string $text): string
    {
        $line = trim(explode("\n", $text)[0], " \t\r#");
        if (mb_strlen($line) <= self::MAX_TITLE) {
            return '' === $line ? 'Changes after the review' : $line;
        }
        $short = mb_substr($line, 0, self::MAX_TITLE - 1);

        return (preg_replace('/\s+\S*$/u', '', $short) ?: $short).'…';
    }
}
