<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * Work stopped for a reason outside the ticket, such as T3 not running. The ticket stays where it was.
 */
final class CannotContinue extends \RuntimeException
{
}
