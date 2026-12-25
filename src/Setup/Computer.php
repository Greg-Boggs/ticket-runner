<?php

declare(strict_types=1);

namespace App\Setup;

use Symfony\Component\Process\ExecutableFinder;

/**
 * Knows what agents can use on this computer.
 */
final readonly class Computer
{
    private const array TOOLS = [
        'git', 'gh', 'make', 'bash', 'docker', 'podman', 'ddev', 'php', 'composer', 'node', 'npm', 'pnpm', 'yarn', 'bun', 'deno', 'python3', 'pip3', 'uv',
        'ruby', 'bundle', 'go', 'cargo', 'java', 'mvn', 'gradle', 'dotnet', 'swift', 'gcc', 'clang', 'cmake', 'sqlite3', 'mysql', 'psql', 'redis-server',
        'google-chrome', 'chromium', 'firefox', 'ffmpeg', 'convert', 'shellcheck',
    ];

    public function describe(): string
    {
        $finder = new ExecutableFinder();
        $tools = array_values(array_filter(self::TOOLS, static fn (string $tool): bool => null !== $finder->find($tool)));

        return \sprintf('%s on %s, with these commands: %s', $this->system(), php_uname('m'), implode(', ', $tools));
    }

    private function system(): string
    {
        $release = is_readable('/etc/os-release') ? (string) file_get_contents('/etc/os-release') : '';

        return match (true) {
            1 === preg_match('/^PRETTY_NAME="?([^"\n]+)/m', $release, $name) => $name[1],
            'Darwin' === \PHP_OS_FAMILY => 'macOS',
            default => php_uname('s'),
        };
    }
}
