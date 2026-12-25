<?php

declare(strict_types=1);

namespace App\Storage;

use App\Runner\AgentStep;
use App\Runner\StepSetting;
use App\T3\AgentChoice;

final readonly class StepSettingStore
{
    public function __construct(private Database $database)
    {
    }

    public function save(int $projectId, AgentStep $step, StepSetting $setting): void
    {
        $this->database->run(
            'INSERT INTO step_setting (project_id, step, agent, model, options, time_limit, problem) VALUES (:project, :step, :agent, :model, :options, :time_limit, NULL)
             ON CONFLICT (project_id, step) DO UPDATE SET agent = excluded.agent, model = excluded.model, options = excluded.options, time_limit = excluded.time_limit, problem = NULL',
            [
                'project' => $projectId,
                'step' => $step->value,
                'agent' => $setting->agent->agent,
                'model' => $setting->agent->model,
                'options' => json_encode((object) $setting->agent->options, \JSON_THROW_ON_ERROR),
                'time_limit' => $setting->timeLimit,
            ],
        );
    }

    /**
     * The step then uses the agent that the build step uses. It keeps its own prompt and time limit.
     */
    public function remove(int $projectId, AgentStep $step): void
    {
        $this->database->run("UPDATE step_setting SET agent = NULL, model = NULL, options = '{}', problem = NULL WHERE project_id = :project AND step = :step", ['project' => $projectId, 'step' => $step->value]);
    }

    /**
     * What you wrote for a step. Null means the original.
     */
    public function prompt(int $projectId, AgentStep $step): ?string
    {
        $prompt = $this->row($projectId, $step)['prompt'] ?? null;

        return null === $prompt ? null : (string) $prompt;
    }

    public function savePrompt(int $projectId, AgentStep $step, ?string $prompt): void
    {
        $this->database->run(
            'INSERT INTO step_setting (project_id, step, prompt) VALUES (:project, :step, :prompt) ON CONFLICT (project_id, step) DO UPDATE SET prompt = excluded.prompt',
            ['project' => $projectId, 'step' => $step->value, 'prompt' => $prompt],
        );
    }

    /**
     * In seconds, or null if none was chosen.
     */
    public function timeLimit(int $projectId, AgentStep $step): ?int
    {
        $limit = $this->row($projectId, $step)['time_limit'] ?? null;

        return null === $limit ? null : (int) $limit;
    }

    public function saveTimeLimit(int $projectId, AgentStep $step, int $seconds): void
    {
        $this->database->run(
            'INSERT INTO step_setting (project_id, step, time_limit) VALUES (:project, :step, :limit) ON CONFLICT (project_id, step) DO UPDATE SET time_limit = excluded.time_limit',
            ['project' => $projectId, 'step' => $step->value, 'limit' => $seconds],
        );
    }

    public function noteProblem(int $projectId, AgentStep $step, ?string $problem): void
    {
        $this->database->run('UPDATE step_setting SET problem = :problem WHERE project_id = :project AND step = :step', ['project' => $projectId, 'step' => $step->value, 'problem' => $problem]);
    }

    /**
     * What T3 last said against a choice, by step.
     *
     * @return array<string, string>
     */
    public function problems(int $projectId): array
    {
        $problems = [];
        foreach ($this->database->select('SELECT step, problem FROM step_setting WHERE project_id = :project AND problem IS NOT NULL', ['project' => $projectId]) as $row) {
            $problems[(string) $row['step']] = (string) $row['problem'];
        }

        return $problems;
    }

    public function find(int $projectId, AgentStep $step): ?StepSetting
    {
        $row = $this->row($projectId, $step);
        if (!isset($row['agent'])) {
            return null;
        }
        $options = [];
        foreach ((array) json_decode((string) $row['options'], true, flags: \JSON_THROW_ON_ERROR) as $name => $value) {
            $options[(string) $name] = \is_scalar($value) ? (string) $value : throw new \UnexpectedValueException('An agent option must be a single value.');
        }

        return new StepSetting(new AgentChoice((string) $row['agent'], (string) $row['model'], $options), (int) ($row['time_limit'] ?? StepSetting::TIME_LIMIT));
    }

    /**
     * @return array<string, scalar|null>
     */
    private function row(int $projectId, AgentStep $step): array
    {
        return $this->database->select('SELECT * FROM step_setting WHERE project_id = :project AND step = :step', ['project' => $projectId, 'step' => $step->value])[0] ?? [];
    }
}
