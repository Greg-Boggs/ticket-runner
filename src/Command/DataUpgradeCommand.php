<?php

declare(strict_types=1);

namespace App\Command;

use App\Storage\Database;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * For install.sh, which lets a new program do this before it takes the place of the old one.
 */
#[AsCommand('data:upgrade', 'Make your data ready for this version', hidden: true)]
final readonly class DataUpgradeCommand
{
    public function __construct(private Database $database)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $this->database->prepare();
        } catch (\RuntimeException $e) {
            $io->getErrorStyle()->error($e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
