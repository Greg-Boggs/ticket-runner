<?php

declare(strict_types=1);

namespace App\Command;

use Twig\Attribute\AsTwigFunction;

/**
 * The app runs as a single built program, or from its source code with PHP.
 */
final class Program
{
    public static function isBuilt(): bool
    {
        // Only the PHP inside the program has this.
        return \function_exists('frankenphp_log');
    }

    #[AsTwigFunction('start_command')]
    public static function startCommand(): string
    {
        return self::isBuilt() ? 'ticket-runner' : 'php bin/console serve';
    }
}
