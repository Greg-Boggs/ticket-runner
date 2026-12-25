<?php

declare(strict_types=1);

namespace App\Project;

use App\Git\Git;

/**
 * The text files in a project's folder that can be its plan, as they are on this computer now.
 */
final readonly class PlanFiles
{
    private const array ENDINGS = ['md', 'markdown', 'rst', 'adoc', 'asciidoc', 'txt'];

    /** Reading stops here. It is more than any plan may have, so a longer file is still refused for its length. */
    private const int MAX_BYTES = 4_000_000;

    public function __construct(
        private Git $git,
    ) {
    }

    /**
     * @return list<string> paths from the project's folder, without files that Git ignores
     *
     * @throws \App\Git\GitException
     */
    public function all(Project $project): array
    {
        $files = array_filter(
            $this->git->files($project->folder, self::ENDINGS),
            static fn (string $file): bool => mb_check_encoding($file, 'UTF-8') && null !== self::path($project, $file),
        );
        natcasesort($files);

        return array_values($files);
    }

    /**
     * @param list<string> $files
     */
    public function likely(array $files): ?string
    {
        return array_find($files, static fn (string $file): bool => 1 === preg_match('~(?<![a-z])plan(?![a-z])[^/]*$~i', $file));
    }

    /**
     * Null means that there is no such file to choose, or that it is not text.
     *
     * @throws \App\Git\GitException
     */
    public function read(Project $project, string $file): ?string
    {
        // Only a file from the list, so an address can never ask for anything else on this computer.
        $path = \in_array($file, $this->all($project), true) ? self::path($project, $file) : null;
        $text = null === $path ? false : @file_get_contents($path, length: self::MAX_BYTES);
        if (false === $text || str_contains($text, "\0")) {
            return null;
        }
        if (self::MAX_BYTES === \strlen($text)) {
            // The end of it can be half a character.
            $text = mb_strcut($text, 0, self::MAX_BYTES - 1, 'UTF-8');
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        return str_replace("\r\n", "\n", str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text);
    }

    /**
     * A link could lead out of the folder, or to a file that Git ignores, so links do not count.
     */
    private static function path(Project $project, string $file): ?string
    {
        $folder = realpath($project->folder);
        $path = $folder.'/'.$file;

        return false !== $folder && realpath($path) === $path && is_file($path) ? $path : null;
    }
}
