<?php

declare(strict_types=1);

namespace App\Command;

use App\Project\InvalidProject;
use App\Project\NewProject;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('project:add', 'Add a project')]
final readonly class ProjectAddCommand
{
    public function __construct(private NewProject $projects)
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
        try {
            $id = $this->projects->add($name, $repository, (string) (realpath($folder) ?: $folder), $account, $allowNoTests);
        } catch (InvalidProject $e) {
            $io->error(array_values($e->problems));

            return Command::FAILURE;
        }
        $io->success(\sprintf('Added project %d. It starts with the setup you saved last. To choose another agent: step:agent %1$d build <agent> <model>', $id));

        return Command::SUCCESS;
    }
}
