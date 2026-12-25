<?php

declare(strict_types=1);

namespace App\Setup;

use App\Project\Project;
use App\Prompt\PromptText;
use App\Runner\AgentStep;
use App\Runner\StepSetting;
use App\Storage\Database;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\T3\AgentChoice;
use App\T3\T3;
use App\T3\T3Exception;

/**
 * Who does each step, with which prompt and for how long at most. T3 has the last word on every agent.
 */
final readonly class Setup
{
    public const int MAX_MINUTES = 24 * 60;

    public function __construct(private Database $database, private ProjectStore $projects, private StepSettingStore $settings, private T3 $t3, private Template $template)
    {
    }

    /**
     * Saves the choices for all steps, or none of them if one is wrong.
     *
     * @param array<string, array{agent: string, model: string, effort: string, prompt?: ?string, minutes?: ?string}> $choices by step. Without an agent, a step that follows the build step
     *                                                                                                                         uses what the build step uses. Without a prompt or minutes, those stay as they are
     *
     * @return array<string, string> what is wrong, by step, or for example by "build.prompt" or "build.minutes"
     *
     * @throws T3Exception
     */
    public function save(Project $project, array $choices): array
    {
        $problems = [];
        $chosen = [];
        foreach (AgentStep::cases() as $step) {
            $choice = $choices[$step->value] ?? ['agent' => '', 'model' => '', 'effort' => ''];
            if (isset($choice['prompt']) && null !== $problem = PromptText::problem($step, $choice['prompt'])) {
                $problems[$step->value.'.prompt'] = $problem;
            }
            if (isset($choice['minutes']) && (!ctype_digit($choice['minutes']) || $choice['minutes'] < 1 || $choice['minutes'] > self::MAX_MINUTES)) {
                $problems[$step->value.'.minutes'] = \sprintf('Write a number of minutes from 1 to %d.', self::MAX_MINUTES);
            }
            if ('' === $choice['agent'] && $step->followsBuild()) {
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

        $this->database->transaction(function () use ($project, $settings, $choices): void {
            foreach (AgentStep::cases() as $step) {
                if (isset($settings[$step->value])) {
                    $this->settings->save($project->id, $step, $settings[$step->value]);
                } else {
                    $this->settings->remove($project->id, $step);
                }
                $prompt = $choices[$step->value]['prompt'] ?? null;
                if (null !== $prompt) {
                    // The original is not saved, so it can get better in a new version of the app.
                    $this->settings->savePrompt($project->id, $step, PromptText::original($step) === $prompt ? null : $prompt);
                }
                $minutes = $choices[$step->value]['minutes'] ?? null;
                if (null !== $minutes) {
                    $this->settings->saveTimeLimit($project->id, $step, 60 * (int) $minutes);
                }
            }
            $this->template->remember($project);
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
