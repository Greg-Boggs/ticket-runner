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
            'INSERT INTO step_setting (project_id, step, agent, model, options, time_limit) VALUES (:project, :step, :agent, :model, :options, :time_limit)
             ON CONFLICT (project_id, step) DO UPDATE SET agent = excluded.agent, model = excluded.model, options = excluded.options, time_limit = excluded.time_limit',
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

    public function find(int $projectId, AgentStep $step): ?StepSetting
    {
        $row = $this->database->select('SELECT * FROM step_setting WHERE project_id = :project AND step = :step', ['project' => $projectId, 'step' => $step->value])[0] ?? null;
        if (null === $row) {
            return null;
        }
        $options = [];
        foreach ((array) json_decode((string) $row['options'], true, flags: \JSON_THROW_ON_ERROR) as $name => $value) {
            $options[(string) $name] = \is_scalar($value) ? (string) $value : throw new \UnexpectedValueException('An agent option must be a single value.');
        }

        return new StepSetting(new AgentChoice((string) $row['agent'], (string) $row['model'], $options), (int) $row['time_limit']);
    }
}
