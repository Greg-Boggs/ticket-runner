<?php

declare(strict_types=1);

namespace App\Prompt;

use App\Runner\AgentStep;

/**
 * Knows the prompts that the app comes with, and how to fill in a prompt.
 */
final class PromptText
{
    /**
     * Two letters at least, so that [x] and [a-z] are just text. So is a link, [like this](https://example.com).
     * A backslash in front makes anything just text.
     */
    private const string PATTERN = '/(\\\\?)\[([a-z]{2}[\w -]*)\](?!\()/i';

    public static function original(AgentStep $step): string
    {
        return match ($step) {
            AgentStep::Docs => <<<'PROMPT'
                Write the documentation for a new project in [repository], from the plan at the end. This is GitHub issue [ticket].

                You are in a new worktree on the branch [branch]. Stay on it. Follow the repository's own instructions if it has any.

                The project is built from these docs, by agents that have not seen the plan. Describe what the project is for, what it does and does not do, how it is put together, and how to run and test it. Use README.md, and Markdown files in docs/ for what is too long for it. Be exact, and keep it short.

                If the plan leaves something open, make a reasonable choice and write it down as an assumption. If it contradicts itself, say so in the docs and report it as undone.

                Do not write any code or configuration. The app stops if the PR changes anything but documentation.

                When the work is done, push this branch and open one PR against [main branch], with "Closes [ticket]" in its description. Do not merge it.

                # The plan

                [plan]
                PROMPT,
            AgentStep::Epics => <<<'PROMPT'
                Split the project in [repository] into epics, from its documentation. You are in a new worktree with the latest [main branch], and the documentation is in README.md and docs/.

                An epic is a part of the project that a person can try once it is finished. Put the epics in the order in which they have to be built, so that none needs a later one. Use as few as make sense. A small project can have just one.

                Together they cover everything in the documentation, and nothing else. Leave out what is already built. If the repository does not run its tests on GitHub for every PR yet, setting that up comes first in the first epic.

                Give each epic a short title without a number, and a text in Markdown that says what it is for, what is in it, what is not, and how to tell that it is complete. Do not write tickets. Someone else splits each epic into tickets later, from your text and the documentation.

                Do not change any files, and do not create anything on GitHub. The app makes the issues from your answer. Nobody is watching, so decide for yourself instead of asking.
                PROMPT,
            AgentStep::Tickets => <<<'PROMPT'
                Split the epic [epic] of [repository] into tickets. The epic is at the end. You are in a new worktree with the latest [main branch], and the project's documentation is in README.md and docs/.

                Another agent does each ticket on its own, in one PR, and sees only that ticket and the repository. So each ticket has to be clear without the others, small enough for one PR, and leave the project working. Together the tickets cover the whole epic, and nothing outside it. Use as few as make sense.

                Say in each ticket why it is needed, what is in it and what is not. Give it acceptance criteria that are end states and not steps, and that an agent can check on this computer: [computer]. Do not ask for anything that needs an account, a secret, a purchase or a person.

                Put the tickets in the order in which they have to be done. Say which ones have to wait for an earlier one, and only where they really need its code. These are the epics, in the order in which they are built, with the tickets they have so far:

                [all epics]

                Do not change any files, and do not create anything on GitHub. The app makes the issues from your answer. Nobody is watching, so decide for yourself instead of asking.

                [epic text]
                PROMPT,
            AgentStep::Build => <<<'PROMPT'
                Do GitHub issue [ticket] in [repository]. Do not start any other ticket.

                You are in a new worktree on the branch [branch]. Stay on it. Follow the repository's own instructions, and run its tests before you finish.

                When the work is done, push this branch and open one PR against the default branch, with "Closes [ticket]" in its description. Do not merge it.

                Nobody is watching, so make reasonable decisions yourself. If something in the ticket cannot be done here, leave it out and report it as undone.

                [ticket text]
                PROMPT,
            AgentStep::FixTests => <<<'PROMPT'
                The tests failed on PR [PR].

                Find the cause, fix it, run the tests, and push to the same branch. Do not skip, delete or weaken a test to make it pass. Do not open another PR.

                If this PR did not cause the failure, for example because a service was down, change nothing and say so.

                # Failed checks

                [test log]
                PROMPT,
            AgentStep::Review => <<<'PROMPT'
                Review PR [PR] in [repository]. You did not write it. The worktree you are in is at the PR's latest commit, [commit].

                Check each acceptance criterion in the issue below, then look for bugs that the tests miss. Report real problems only, and not style or taste. An empty list is a good answer if the PR is right.

                This is the only review the PR gets. Do not change, push or post anything. The app posts your findings.

                [ticket text]
                PROMPT,
            AgentStep::Report => <<<'PROMPT'
                The project in [repository] is finished. Write a summary for its owner, who has not followed the work. You are in a new worktree with the latest [main branch].

                Say in plain words what was built, how to start using it, and what is missing or weak compared to the documentation. Look at the code and try it where you can. The list below is what other agents said about their own work, so do not take their word for it.

                Use at most 250 words of plain text, in short paragraphs, without Markdown. Leave out how many tickets and PRs there were, and which were skipped. The app adds that.

                Do not change any files, and do not create anything on GitHub. Nobody is watching, so decide for yourself instead of asking.

                # What was done

                [work]
                PROMPT,
            AgentStep::FixReview => <<<'PROMPT'
                Another agent reviewed PR [PR] and found the problems below.

                Fix each one, run the tests, and push to the same branch. If you think a finding is wrong, change nothing for it and say why. Answer every finding by its number. Do not open another PR.

                [findings]
                PROMPT,
            AgentStep::FixConflict => <<<'PROMPT'
                PR [PR] cannot merge, because it conflicts with [main branch].

                Fetch origin, merge origin/[main branch] into the branch, and resolve the conflicts. Keep what both sides set out to do. Look at the history of [main branch] to see why it changed. Then run the tests and push to the same branch. Do not rebase, force a push or open another PR.
                PROMPT,
        };
    }

    /**
     * Why a prompt cannot be used for a step, or null if it can.
     */
    public static function problem(AgentStep $step, string $text): ?string
    {
        if ('' === trim($text)) {
            return 'Write a prompt, or restore the original.';
        }
        preg_match_all(self::PATTERN, $text, $found, \PREG_SET_ORDER);
        foreach ($found as [, $escape, $name]) {
            if ('' !== $escape) {
                continue;
            }
            $placeholder = self::find($name);
            if (null === $placeholder) {
                return \sprintf('The app has nothing to fill in for [%1$s]. Use the buttons below the text, or write \[%1$s] if the brackets are part of what you want to say.', $name);
            }
            if (!\in_array($placeholder, Placeholder::in($step), true)) {
                return \sprintf('%s cannot be filled in at this step.', $placeholder->written());
            }
        }

        return null;
    }

    /**
     * Fills in everything at once, so what is filled in is never searched for placeholders. Only the values that the text needs are asked for.
     *
     * @param callable(Placeholder): string $value
     */
    public static function fill(string $text, callable $value): string
    {
        $values = [];

        return preg_replace_callback(self::PATTERN, static function (array $match) use ($value, &$values): string {
            $placeholder = '' === $match[1] ? self::find($match[2]) : null;

            return null === $placeholder ? '['.$match[2].']' : $values[$placeholder->value] ??= $value($placeholder);
        }, $text) ?? throw new \UnexpectedValueException('A prompt has to be valid text.');
    }

    private static function find(string $name): ?Placeholder
    {
        return array_find(Placeholder::cases(), static fn (Placeholder $placeholder): bool => 0 === strcasecmp($placeholder->value, trim($name)));
    }
}
