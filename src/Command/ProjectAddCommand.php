<?php

declare(strict_types=1);

namespace App\Command;

use App\GitHub\Repository;
use App\Storage\ProjectStore;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('project:add', 'Add a project')]
final readonly class ProjectAddCommand
{
    public function __construct(private ProjectStore $projects)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('A name for the project')] string $name,
        #[Argument('The GitHub repository, as owner/name')] string $repository,
        #[Argument('The folder of the project in T3')] string $folder,
        #[Argument('The GitHub account to use')] string $account,
        #[Option('Carry on when a PR has no tests')] bool $allowNoTests = false,
    ): int {
        $path = realpath($folder);
        if (false === $path || !is_dir($path)) {
            $io->error(\sprintf('There is no folder "%s".', $folder));

            return Command::FAILURE;
        }
        $id = $this->projects->add($name, new Repository($repository, $account)->name, $path, $account, $allowNoTests);
        $io->success(\sprintf('Added project %d. Next, choose an agent: step:agent %1$d build <agent> <model>', $id));

        return Command::SUCCESS;
    }
}
