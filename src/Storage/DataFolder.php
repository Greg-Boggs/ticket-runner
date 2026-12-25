<?php

declare(strict_types=1);

namespace App\Storage;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where the app keeps its data. It lives outside the program, so an update never touches it.
 */
final readonly class DataFolder
{
    public function __construct(
        #[Autowire('%env(TICKET_RUNNER_DATA)%')]
        private string $configured = '',
    ) {
    }

    public function path(): string
    {
        if ('' !== $this->configured) {
            return rtrim($this->configured, '/');
        }
        $shared = getenv('XDG_DATA_HOME');
        if (false !== $shared && str_starts_with($shared, '/')) {
            return $shared.'/ticket-runner';
        }
        $home = getenv('HOME');
        if (false === $home || '' === $home) {
            throw new \RuntimeException('Cannot find your home folder. Set TICKET_RUNNER_DATA to a folder for the app\'s data.');
        }

        return $home.'/.local/share/ticket-runner';
    }
}
