<?php

declare(strict_types=1);

namespace App\Runner;

use App\GitHub\GitHub;
use App\Prompt\Placeholder;
use App\Prompt\PromptWriter;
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

    /** For when there is only a note from you, and no finding to answer. */
    private const array NOTE_RESULT = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['summary', 'try'],
        'properties' => [
            'summary' => ['type' => 'string', 'description' => 'What you did with the note, in a few sentences. If you did not do all of it, say what is left and why.'],
            'try' => ['type' => 'string', 'description' => 'How the owner can try the change on their own computer: the commands to run or the pages to open, and what they should see. Empty if there is nothing to see.'],
        ],
    ];

    public function __construct(
        private GitHub $gitHub,
        private PullRequests $pullRequests,
        private AgentWork $agents,
        private FindingStore $findings,
        private PromptWriter $prompts,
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
            $format = [] === $unanswered ? self::NOTE_RESULT : self::RESULT;
            $work = $this->agents->resume($ticket, AgentStep::FixReview, $format)
                ?? $this->agents->carryOn($ticket, AgentStep::FixReview, $pr->commit, [] === $unanswered ? self::onlyNote($pr->number) : $this->prompts->write($ticket, AgentStep::FixReview, [
                    Placeholder::Pr->value => '#'.$pr->number,
                    Placeholder::Commit->value => $pr->commit,
                    Placeholder::Findings->value => PromptWriter::findings($findings),
                ]), $format);
            $outcome = $work->outcome;
            $problem = AgentWork::problem($outcome);
            if (null !== $problem) {
                return $problem;
            }
            if ([] === $unanswered) {
                return new Happening(TicketEvent::FindingsAnswered, \is_string($outcome->result['summary'] ?? null) ? $outcome->result['summary'] : 'The agent read your note.');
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
        return "Do what the note below asks for PR #{$pr}, run the tests, and push to the same branch. Do not open another PR.";
    }
}
