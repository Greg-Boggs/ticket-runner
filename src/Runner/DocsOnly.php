<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * Knows documentation by its name: everything in docs/, Markdown and the like anywhere, and files such as LICENSE.
 */
final class DocsOnly
{
    // Not .txt, because requirements.txt and CMakeLists.txt do something.
    private const string PATTERN = '~^docs?/|\.(?:md|markdown|rst|adoc|asciidoc)$|(?:^|/)(?:README|LICEN[CS]E|COPYING|NOTICE|AUTHORS|CONTRIBUTING|CHANGELOG)(?:\.txt)?$~i';

    /**
     * @param list<string> $files
     *
     * @return list<string> the ones that are not documentation
     */
    public static function others(array $files): array
    {
        return array_values(array_filter($files, static fn (string $file): bool => 1 !== preg_match(self::PATTERN, $file)));
    }
}
