<?php

declare(strict_types=1);

namespace App\Setup;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Storage\ReadyStore;
use App\T3\T3;
use App\T3\T3Exception;
use Symfony\Component\Clock\ClockInterface;

/**
 * Looks whether t3 and gh are installed, recent enough, running and signed in.
 *
 * This takes a second or two. So pages show what the last look found, and the part of them that keeps itself up to
 * date looks again from time to time.
 */
final readonly class Doctor
{
    /** Older ones cannot make an issue that belongs to an epic and waits for others. */
    private const string OLDEST_GH = '2.94.0';

    private const int WHEN_FINE = 60;
    private const int WHEN_NOT = 10;

    public function __construct(private T3 $t3, private GitHub $gitHub, private ReadyStore $store, private ClockInterface $clock)
    {
    }

    /**
     * Looks if the last time is too long ago, and tells what is known.
     */
    public function look(): Readiness
    {
        $last = $this->store->last();
        if ($this->store->claim($this->clock->now()->getTimestamp(), null !== $last && [] === $last->problems ? self::WHEN_FINE : self::WHEN_NOT)) {
            $last = $this->examine();
            $this->store->save($last);
        }

        return $last ?? new Readiness();
    }

    private function examine(): Readiness
    {
        $warnings = [];
        $problems = [];
        if (null !== $problem = $this->t3($warnings)) {
            $problems[] = $problem;
        }
        $accounts = [];
        if (null !== $problem = $this->gitHub($accounts)) {
            $problems[] = $problem;
        }

        return new Readiness($problems, $warnings, $accounts);
    }

    /**
     * @param list<string> $warnings
     */
    private function t3(array &$warnings): ?Problem
    {
        try {
            $version = $this->t3->version();
            if (null === $version) {
                return new Problem('T3 Code is not installed, or its "t3" command cannot be found. Install the desktop app from https://t3.codes, or run:', 'npm install --global t3');
            }
            if (!$this->t3->isRunning()) {
                return new Problem('T3 Code is not running. Open its desktop app, or run this in another terminal:', 't3 serve');
            }
        } catch (T3Exception $e) {
            return str_contains($e->getMessage(), 'Unknown subcommand')
                ? new Problem('This T3 Code is too old. It cannot start agents for another app.', 't3 update')
                : new Problem('T3 Code does not work: '.$e->getMessage().' To find out more, run:', 't3 doctor');
        }
        if (!\in_array($version, T3::TESTED, true)) {
            $warnings[] = \sprintf('Ticket Runner has not been tested with T3 Code %s, only with %s. It will probably work. If something odd happens, this can be the reason.', $version, implode(' and ', T3::TESTED));
        }

        return null;
    }

    /**
     * @param list<string> $accounts
     */
    private function gitHub(array &$accounts): ?Problem
    {
        try {
            $version = $this->gitHub->version();
            if (null === $version) {
                return new Problem('The GitHub command "gh" is not installed, or cannot be found. See https://cli.github.com for how to install it on your system. With Homebrew:', 'brew install gh');
            }
            if (version_compare($version, self::OLDEST_GH, '<')) {
                return new Problem(\sprintf('The GitHub command "gh" is too old. This is %s, and at least %s is needed. See https://cli.github.com for how to update it on your system. With Homebrew:', $version, self::OLDEST_GH), 'brew upgrade gh');
            }
            $accounts = $this->gitHub->accounts();
        } catch (GitHubException $e) {
            return new Problem($e->getMessage().' To see more, run:', 'gh auth status');
        }

        return [] === $accounts ? new Problem('The GitHub command "gh" is not signed in.', 'gh auth login') : null;
    }
}
