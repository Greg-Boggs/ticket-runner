<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\Storage\FindingStore;
use App\Ticket\TicketEvent;

/**
 * Sends the review's findings to the thread that built the ticket, and records what became of each one.
 */
final readonly class FixReviewStep
{
    private const array RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['answers'],
        'properties' => [
            'answers' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['finding', 'fixed', 'reason'],
                    'properties' => [
                        'finding' => ['type' => 'integer', 'description' => 'The number of the finding.'],
                        'fixed' => ['type' => 'boolean'],
                        'reason' => ['type' => 'string', 'description' => 'What you changed, or why you did not.'],
                    ],
                ],
            ],
        ],
    ];

    public function __construct(
        private GitHub $gitHub,
        private PullRequests $pullRequests,
        private AgentWork $agents,
        private FindingStore $findings,
    ) {
    }

    public function fix(Ticket $ticket): Happening
    {
        $pr = $this->pullRequests->open($ticket);
        if (null === $pr) {
            return new Happening(TicketEvent::PrMissing, 'The PR is no longer open.');
        }
        $findings = $this->findings->forTicket($ticket->id);
        $unanswered = array_filter($findings, static fn (Finding $finding): bool => null === $finding->fixed);
        if ([] !== $unanswered || null !== $ticket->note) {
            $work = $this->agents->resume($ticket, AgentStep::FixReview, self::RESULT)
                ?? $this->agents->carryOn($ticket, AgentStep::FixReview, $pr->commit, [] === $unanswered ? self::onlyNote($pr->number) : self::prompt($pr->number, $findings), self::RESULT);
            $outcome = $work->outcome;
            $problem = AgentWork::problem($outcome);
            if (null !== $problem) {
                return $problem;
            }
            if ([] === $unanswered) {
                return new Happening(TicketEvent::FindingsAnswered, 'The agent read your note.');
            }
            $findings = self::answer($findings, $outcome->result);
            $claimed = array_filter($findings, static fn (Finding $finding): bool => true === $finding->fixed);
            if ([] !== $claimed && !$this->pullRequests->hasMovedFrom($ticket, $work->commit)) {
                return new Happening(TicketEvent::AgentFailed, 'The agent says it fixed the review, but it pushed nothing.');
            }
            $this->findings->save($ticket->id, $findings);
        }
        $this->gitHub->postComment($ticket->repository, $pr->number, 'answers to the review of #'.$ticket->number, self::write($findings));

        return new Happening(TicketEvent::FindingsAnswered, \sprintf(
            '%d of %d findings fixed',
            \count(array_filter($findings, static fn (Finding $finding): bool => true === $finding->fixed)),
            \count($findings),
        ));
    }

    /**
     * Every finding gets an answer. One that the agent left out counts as not fixed.
     *
     * @param list<Finding>             $findings
     * @param array<string, mixed>|null $result
     *
     * @return list<Finding>
     */
    private static function answer(array $findings, ?array $result): array
    {
        $answers = [];
        foreach (\is_array($result['answers'] ?? null) ? $result['answers'] : [] as $row) {
            if (\is_array($row) && \is_int($row['finding'] ?? null) && \is_bool($row['fixed'] ?? null) && \is_string($row['reason'] ?? null)) {
                $answers[$row['finding']] = [$row['fixed'], $row['reason']];
            }
        }

        return array_map(static function (Finding $finding) use ($answers): Finding {
            [$fixed, $reason] = $answers[$finding->number] ?? [false, 'The agent did not answer this finding.'];
            if (!$fixed && '' === trim($reason)) {
                $reason = 'The agent gave no reason.';
            }

            return new Finding($finding->number, $finding->severity, $finding->file, $finding->problem, $fixed, $reason);
        }, $findings);
    }

    /**
     * @param list<Finding> $findings
     */
    private static function write(array $findings): string
    {
        return "What became of the review:\n\n".implode("\n", array_map(
            static fn (Finding $finding): string => \sprintf('%d. **%s.** %s', $finding->number, true === $finding->fixed ? 'Fixed' : 'Not fixed', $finding->reason),
            $findings,
        ));
    }

    private static function onlyNote(int $pr): string
    {
        return "Do what the note below asks for PR #{$pr}, run the tests, and push to the same branch. Do not open another PR. There are no review findings, so return an empty list of answers.";
    }

    /**
     * @param list<Finding> $findings
     */
    private static function prompt(int $pr, array $findings): string
    {
        $list = implode("\n\n", array_map(
            static fn (Finding $finding): string => \sprintf('%d. [%s] %s: %s', $finding->number, $finding->severity, $finding->file, $finding->problem),
            $findings,
        ));

        return <<<PROMPT
            Another agent reviewed PR #{$pr} and found the problems below.

            Fix each one, run the tests, and push to the same branch. If you think a finding is wrong, change nothing for it and say why. Answer every finding by its number. Do not open another PR.

            {$list}
            PROMPT;
    }
}
