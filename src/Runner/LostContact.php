<?php

declare(strict_types=1);

namespace App\Runner;

/**
 * T3 stopped answering in the middle of a job. Trying again finds out what became of it.
 */
final class LostContact extends CannotContinue
{
}
