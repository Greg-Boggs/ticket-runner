<?php

declare(strict_types=1);

namespace App\Project;

use App\Git\Git;
use App\Git\GitException;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\GitHub\Repository;
use App\Setup\Template;
use App\Storage\ProjectStore;
use App\T3\T3;
use App\T3\T3Exception;

/**
 * Adds a project, after checking everything that would otherwise only fail once an agent is at work.
 */
final readonly class NewProject
{
    public function __construct(
        private ProjectStore $projects,
        private GitHub $gitHub,
        private T3 $t3,
        private Git $git,
        private Template $template,
    ) {
    }

    /**
     * @throws InvalidProject
     */
    public function add(string $name, string $repository, string $folder, string $account, bool $allowNoTests): int
    {
        $problems = [];
        if ('' === $name = trim($name)) {
            $problems['name'] = 'Give the project a name.';
        }
        if ('' === $account = trim($account)) {
            $problems['account'] = 'Choose a GitHub account.';
        }
        $found = null;
        try {
            // An address copied from the browser or from Git will do as well.
            $given = preg_replace('~^(?:https://github\.com/|git@github\.com:)|/$|\.git$~', '', trim($repository)) ?? '';
            $found = new Repository($given, $account);
        } catch (\InvalidArgumentException) {
            $problems['repository'] = 'Write the repository as owner/name.';
        }
        if (null !== $found && '' !== $account) {
            try {
                $access = $this->gitHub->access($found);
                $found = $access->repository;
                if (!$access->canWrite) {
                    $problems['account'] = \sprintf('%s cannot write to %s. Choose another account, or ask its owner for write access.', $account, $found->name);
                } elseif (null !== $other = $this->projects->nameFor($found->name)) {
                    $problems['repository'] = \sprintf('%s is already in the project "%s".', $found->name, $other);
                }
            } catch (GitHubException $e) {
                $problems['repository'] = $e->getMessage();
            }
        }

        $path = $this->path(trim($folder));
        if (null === $path) {
            $problems['folder'] = 'There is no such folder on this computer. Write the full path.';
        } elseif (null !== $problem = $this->problemWith($path, $found)) {
            $problems['folder'] = $problem;
        }
        if ([] !== $problems || null === $found || null === $path) {
            throw new InvalidProject($problems ?: ['repository' => 'The project cannot be added.']);
        }

        $id = $this->projects->add($name, $found->name, $path, $account, $allowNoTests);
        $this->template->copyTo($id);

        return $id;
    }

    private function path(string $folder): ?string
    {
        $home = getenv('HOME');
        if (false !== $home && ('~' === $folder || str_starts_with($folder, '~/'))) {
            $folder = $home.substr($folder, 1);
        }
        // Anything else would depend on where the app happens to run.
        $path = str_starts_with($folder, '/') ? realpath($folder) : false;

        return false !== $path && is_dir($path) ? $path : null;
    }

    private function problemWith(string $path, ?Repository $repository): ?string
    {
        try {
            $origin = $this->git->origin($path);
        } catch (GitException) {
            return 'This folder is not a Git repository with a remote named "origin".';
        }
        // Agents push to origin, and the app looks for their work in the repository. They have to be the same one.
        if (null !== $repository && 1 !== preg_match('~[/:]'.preg_quote($repository->name, '~').'(?:\.git)?/?$~Di', $origin)) {
            return \sprintf('This folder does not belong to %s. Its "origin" is another repository.', $repository->name);
        }
        try {
            return $this->t3->hasProject($path) ? null : 'This folder is not a project in T3 Code. Add it there first.';
        } catch (T3Exception $e) {
            return 'T3 Code could not be asked about this folder. '.$e->getMessage();
        }
    }
}
