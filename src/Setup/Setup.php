<?php

declare(strict_types=1);

namespace App\Setup;

use App\Project\Project;
use App\Runner\AgentStep;
use App\Runner\StepSetting;
use App\Storage\Database;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\T3\AgentChoice;
use App\T3\T3;
use App\T3\T3Exception;

/**
 * Who does each step. T3 has the last word on every choice.
 */
final readonly class Setup
{
    public function __construct(private Database $database, private ProjectStore $projects, private StepSettingStore $settings, private T3 $t3)
    {
    }

    /**
     * Saves the choices for all steps, or none of them if one is wrong.
     *
     * @param array<string, array{agent: string, model: string, effort: string}> $choices by step. Without an agent, a step that carries on uses what the build step uses
     *
     * @return array<string, string> what is wrong, by step
     *
     * @throws T3Exception
     */
    public function save(Project $project, array $choices): array
    {
        $problems = [];
        $chosen = [];
        foreach (AgentStep::cases() as $step) {
            $choice = $choices[$step->value] ?? ['agent' => '', 'model' => '', 'effort' => ''];
            if ('' === $choice['agent'] && $step->carriesOn()) {
                continue;
            }
            if ('' === $choice['agent'] || '' === $choice['model']) {
                $problems[$step->value] = 'Choose an agent and a model.';
            } elseif (1 !== preg_match('~^\w[\w.:/@\[\]-]*$~', $choice['agent']) || 1 !== preg_match('~^\w[\w.:/@\[\]-]*$~', $choice['model'])) {
                $problems[$step->value] = 'Names of agents and models have no spaces or special characters.';
            } else {
                $chosen[$step->value] = $choice;
            }
        }

        $settings = [];
        $answers = $this->t3->describe($project->folder, array_values(array_map(static fn (array $choice): array => [$choice['agent'], $choice['model']], $chosen)));
        foreach (array_keys($chosen) as $at => $name) {
            $old = $this->settings->find($project->id, AgentStep::from($name));
            $agent = self::choice($chosen[$name], $answers[$at]->effortOption, $old?->agent);
            $problem = '' !== $chosen[$name]['effort'] && null === $answers[$at]->problem && null === $answers[$at]->effortOption
                ? \sprintf('%s has no effort to choose.', $chosen[$name]['model'])
                : $answers[$at]->problemWith($agent);
            if (null !== $problem) {
                $problems[$name] = $problem;
            }
            $settings[$name] = null === $old ? new StepSetting($agent) : new StepSetting($agent, $old->timeLimit);
        }
        if ([] !== $problems) {
            return $problems;
        }

        $this->database->transaction(function () use ($project, $settings): void {
            foreach (AgentStep::cases() as $step) {
                if (isset($settings[$step->value])) {
                    $this->settings->save($project->id, $step, $settings[$step->value]);
                } else {
                    $this->settings->remove($project->id, $step);
                }
            }
        });

        return [];
    }

    /**
     * Asks T3 whether it still offers every saved choice. Go is off while one of them does not work.
     *
     * @return list<string> what is wrong
     *
     * @throws T3Exception
     */
    public function check(int $projectId): array
    {
        $project = $this->projects->find($projectId) ?? throw new \OutOfBoundsException(\sprintf('There is no project %d.', $projectId));
        $choices = [];
        foreach (AgentStep::cases() as $step) {
            if (null !== $setting = $this->settings->find($projectId, $step)) {
                $choices[] = [$step, $setting->agent];
            }
        }
        // Several steps often have the same choice.
        $questions = [];
        foreach ($choices as [, $choice]) {
            $questions[$choice->agent.' '.$choice->model] = [$choice->agent, $choice->model];
        }
        $answers = array_combine(array_keys($questions), $this->t3->describe($project->folder, array_values($questions)));

        $problems = [];
        foreach ($choices as [$step, $choice]) {
            $problem = $answers[$choice->agent.' '.$choice->model]->problemWith($choice);
            $this->settings->noteProblem($projectId, $step, $problem);
            if (null !== $problem) {
                $problems[] = \sprintf('%s: %s Choose again on the Setup page.', $step->label(), $problem);
            }
        }

        return $problems;
    }

    /**
     * @param array{agent: string, model: string, effort: string} $chosen
     */
    private static function choice(array $chosen, ?string $effortOption, ?AgentChoice $old): AgentChoice
    {
        // Options that are not on the page stay, as long as they are for the same model.
        $options = null !== $old && [$old->agent, $old->model] === [$chosen['agent'], $chosen['model']] ? $old->options : [];
        unset($options['effort'], $options['reasoningEffort']);
        if ('' !== $chosen['effort'] && null !== $effortOption) {
            $options[$effortOption] = $chosen['effort'];
        }

        return new AgentChoice($chosen['agent'], $chosen['model'], $options);
    }
}
