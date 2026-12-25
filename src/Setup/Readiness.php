<?php

declare(strict_types=1);

namespace App\Setup;

/**
 * Whether t3 and gh can be used, as far as the last look could tell.
 */
final readonly class Readiness
{
    /**
     * @param list<Problem> $problems
     * @param list<string>  $warnings nothing that has to be fixed
     * @param list<string>  $accounts the GitHub accounts that are signed in
     */
    public function __construct(
        public array $problems = [],
        public array $warnings = [],
        public array $accounts = [],
    ) {
    }

    /**
     * The same, seen from a project that works as this GitHub account.
     */
    public function for(string $account): self
    {
        if ([] === $this->accounts || \in_array(strtolower($account), array_map(strtolower(...), $this->accounts), true)) {
            return $this;
        }

        return new self([...$this->problems, new Problem(\sprintf('The GitHub account "%s", which this project uses, is not signed in.', $account), 'gh auth login')], $this->warnings, $this->accounts);
    }
}
