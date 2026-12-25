<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\GitHub\Issue;
use App\GitHub\PullRequest;
use App\Storage\FindingStore;
use App\Storage\JobStore;
use App\T3\OutcomeKind;
use App\Ticket\TicketEvent;

/**
 * Has an agent that did not see the build review the PR, and posts what it found.
 */
final readonly class ReviewStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['findings'],
        'properties' => [
            'findings' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['severity', 'file', 'problem'],
                    'properties' => [
                        'severity' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                        'file' => ['type' => 'string', 'description' => 'The path, with a line number if there is one.'],
                        'problem' => ['type' => 'string', 'description' => 'What is wrong, and when it goes wrong.'],
                    ],
                ],
            ],
        ],
    ];

    public function __construct(
        private GitHub $gitHub,
        private PullRequests $pullRequests,
        private AgentWork $agents,
        private JobStore $jobs,
        private FindingStore $findings,
    ) {
    }

    public function review(Ticket $ticket): Happening
    {
        $pr = $this->pullRequests->open($ticket);
        if (null === $pr) {
            return new Happening(TicketEvent::PrMissing, 'The PR is no longer open.');
        }

        $findings = $this->earlier($ticket);
        if (null === $findings) {
            if ($pr->commit !== $ticket->testedCommit) {
                return new Happening(TicketEvent::HeadMoved, 'Something was pushed after the tests passed.');
            }
            // A review that was cut short keeps its number, so T3 will not start it twice.
            $attempt = 1 + \count(array_filter($this->reviews($ticket), static fn (array $job): bool => null !== $job['ended_at']));
            $outcome = $this->agents->start(
                $ticket,
                AgentStep::Review,
                $attempt,
                self::prompt($ticket, $pr, $this->gitHub->issue($ticket->repository, $ticket->number)),
                self::RESULT,
                $pr->commit,
                \sprintf('review/%d-%d', $ticket->number, $attempt),
            );
            $problem = AgentWork::problem($outcome);
            if (null !== $problem) {
                return $problem;
            }
            $findings = self::read($outcome->result);
            if (null === $findings) {
                return new Happening(TicketEvent::AgentFailed, 'The reviewer did not return a list of findings. '.$outcome->message);
            }
        }

        $this->findings->save($ticket->id, $findings);
        $this->gitHub->postReview($ticket->repository, $pr->number, $ticket->testedCommit ?? $pr->commit, 'review of #'.$ticket->number, self::write($findings));

        return [] === $findings
            ? new Happening(TicketEvent::ReviewFoundNothing)
            : new Happening(TicketEvent::ReviewFoundProblems, \sprintf('%d findings', \count($findings)));
    }

    /**
     * The result of a review that finished just before the app stopped. There is only ever one review of a PR.
     *
     * @return list<Finding>|null
     */
    private function earlier(Ticket $ticket): ?array
    {
        foreach ($this->reviews($ticket) as $job) {
            if (OutcomeKind::Completed->value === $job['outcome']) {
                return self::read((array) json_decode((string) $job['result'], true));
            }
        }

        return null;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    private function reviews(Ticket $ticket): array
    {
        return array_values(array_filter($this->jobs->forTicket($ticket->id), static fn (array $job): bool => AgentStep::Review->value === $job['step']));
    }

    /**
     * @param array<mixed>|null $result
     *
     * @return list<Finding>|null
     */
    private static function read(?array $result): ?array
    {
        if (!\is_array($result['findings'] ?? null)) {
            return null;
        }
        $findings = [];
        foreach ($result['findings'] as $row) {
            if (!\is_array($row) || !\is_string($row['severity'] ?? null) || !\is_string($row['file'] ?? null) || !\is_string($row['problem'] ?? null)) {
                return null;
            }
            $findings[] = new Finding(\count($findings) + 1, $row['severity'], $row['file'], $row['problem']);
        }

        return $findings;
    }

    /**
     * @param list<Finding> $findings
     */
    private static function write(array $findings): string
    {
        if ([] === $findings) {
            return 'The AI review found no problems.';
        }

        return "The AI review found:\n\n".implode("\n", array_map(
            static fn (Finding $finding): string => \sprintf('%d. **%s**, `%s`: %s', $finding->number, ucfirst($finding->severity), str_replace('`', '', $finding->file), $finding->problem),
            $findings,
        ));
    }

    private static function prompt(Ticket $ticket, PullRequest $pr, Issue $issue): string
    {
        return <<<PROMPT
            Review PR #{$pr->number} in {$ticket->repository->name}. You did not write it. The worktree you are in is at the PR's latest commit, {$pr->commit}.

            Check each acceptance criterion in the issue below, then look for bugs that the tests miss. Report real problems only, and not style or taste. An empty list is a good answer if the PR is right.

            This is the only review the PR gets. Do not change, push or post anything. The app posts your findings.

            # {$issue->title}

            {$issue->body}
            PROMPT;
    }
}
