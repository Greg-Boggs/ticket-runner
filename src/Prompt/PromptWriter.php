<?php

declare(strict_types=1);

namespace App\Prompt;

use App\GitHub\GitHub;
use App\Runner\AgentStep;
use App\Runner\Finding;
use App\Runner\Ticket;
use App\Setup\Computer;
use App\Storage\JobStore;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;

/**
 * Writes the prompt of a step for one ticket, from your text or the original. The preview gets its text here too.
 */
final readonly class PromptWriter
{
    /** Of one ticket, in the list of all of them. */
    private const int MAX_SUMMARY = 600;

    public function __construct(private StepSettingStore $settings, private ProjectStore $projects, private GitHub $gitHub, private Computer $computer, private JobStore $jobs)
    {
    }

    /**
     * @param array<string, string|callable(): string> $values what the step itself knows, by placeholder
     * @param string|null                              $text   to try a text that is not saved
     */
    public function write(Ticket $ticket, AgentStep $step, array $values = [], ?string $text = null): string
    {
        $text ??= $this->settings->prompt($ticket->projectId, $step) ?? PromptText::original($step);

        return PromptText::fill($text, function (Placeholder $placeholder) use ($ticket, $values): string {
            $value = $values[$placeholder->value] ?? null;
            if (null !== $value) {
                return \is_string($value) ? $value : $value();
            }

            return match ($placeholder) {
                Placeholder::Plan => (string) $this->projects->plan($ticket->projectId),
                Placeholder::AllEpics => $this->epics($ticket->projectId),
                Placeholder::Work => $this->work($ticket->projectId),
                Placeholder::Computer => $this->computer->describe(),
                Placeholder::Ticket => '#'.$ticket->number,
                Placeholder::TicketText => $this->issue($ticket),
                Placeholder::Repository => $ticket->repository->name,
                Placeholder::Branch => $ticket->branch(),
                Placeholder::MainBranch => $this->gitHub->defaultBranch($ticket->repository),
                default => throw new \LogicException(\sprintf('%s has no value here.', $placeholder->written())),
            };
        });
    }

    /**
     * @param list<Finding> $findings
     */
    public static function findings(array $findings): string
    {
        return implode("\n\n", array_map(
            static fn (Finding $finding): string => \sprintf('%d. [%s] %s: %s', $finding->number, $finding->severity, $finding->file, $finding->problem),
            $findings,
        ));
    }

    /**
     * The epics that the app made, each with its tickets.
     */
    public function epics(int $projectId): string
    {
        $tickets = [];
        foreach ($this->projects->tickets($projectId) as $row) {
            $tickets[(int) $row['epic_number']][] = \sprintf("\n  - #%d %s", $row['number'], $row['title']);
        }
        $lines = [];
        foreach ($this->projects->plannedEpics($projectId) as $number => $title) {
            $lines[] = \sprintf('- #%d %s%s', $number, $title, implode('', $tickets[$number] ?? [' (no tickets yet)']));
        }

        return implode("\n", $lines);
    }

    private function work(int $projectId): string
    {
        $results = $this->jobs->results($projectId, AgentStep::Docs, AgentStep::Build);
        $lines = [];
        $epic = null;
        foreach ($this->projects->tickets($projectId) as $row) {
            if ($epic !== $row['epic_title'] && null !== $row['epic_title']) {
                $lines[] = "\n".$row['epic_title'].':';
            }
            $epic = $row['epic_title'];
            $result = $results[(int) $row['id']] ?? [];
            $line = \sprintf('- #%d %s (%s)', $row['number'], $row['title'], $row['state']);
            foreach (['summary' => ': %s', 'undone' => ' Not done: %s'] as $name => $format) {
                if (\is_string($result[$name] ?? null) && '' !== trim($result[$name])) {
                    $line .= \sprintf($format, mb_strimwidth((string) preg_replace('/\s+/', ' ', trim($result[$name])), 0, self::MAX_SUMMARY, '…'));
                }
            }
            $lines[] = $line;
        }

        return trim(implode("\n", $lines));
    }

    private function issue(Ticket $ticket): string
    {
        $issue = $this->gitHub->issue($ticket->repository, $ticket->number);

        $text = \sprintf("# %s\n\n%s", $issue->title, $issue->body);

        // The issue does not have the plan in it, and a reviewer cannot judge the docs without it.
        return $ticket->isDocs ? $text."\n\n# The plan\n\n".$this->projects->plan($ticket->projectId) : $text;
    }
}
