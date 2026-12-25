<?php

declare(strict_types=1);

namespace App\Setup;

use App\Project\Project;
use App\Prompt\Placeholder;
use App\Runner\AgentStep;
use App\Storage\Database;
use App\Storage\ProjectStore;

/**
 * Remembers the last setup that was saved, and gives a copy of it to every new project.
 */
final readonly class Template
{
    /** What the tokens of GitHub, OpenAI, Anthropic and others look like. */
    private const string TOKEN = '/\b(?:gh[pousr]_|github_pat_|sk-)[\w-]{16,}/';

    public function __construct(private Database $database, private ProjectStore $projects)
    {
    }

    public function remember(Project $project): void
    {
        $this->database->transaction(function () use ($project): void {
            $this->database->run('DELETE FROM template');
            foreach ($this->rows($project->id) as $row) {
                $prompt = null === $row['prompt'] ? null : self::general($project, (string) $row['prompt']);
                $this->database->insert('template', ['prompt' => $prompt] + $row);
            }
        });
    }

    /**
     * Call this once, for a project that has no setup yet.
     */
    public function copyTo(int $projectId): void
    {
        $this->database->transaction(function () use ($projectId): void {
            if ([] === $this->database->select('SELECT step FROM template')) {
                // Projects from before there was a template.
                $last = $this->database->select('SELECT MAX(project_id) AS id FROM step_setting')[0]['id'] ?? null;
                $project = null === $last ? null : $this->projects->find((int) $last);
                if (null === $project) {
                    return;
                }
                $this->remember($project);
            }
            $this->database->run(
                'INSERT INTO step_setting (project_id, step, agent, model, options, time_limit, prompt) SELECT :project, step, agent, model, options, time_limit, prompt FROM template',
                ['project' => $projectId],
            );
        });
    }

    /**
     * The steps whose prompt is not passed on, because it says something that belongs to this project alone.
     *
     * @return list<AgentStep>
     */
    public function leftOut(Project $project): array
    {
        $prompts = array_column($this->rows($project->id), 'prompt', 'step');

        return array_values(array_filter(
            AgentStep::cases(),
            static fn (AgentStep $step): bool => isset($prompts[$step->value]) && null === self::general($project, (string) $prompts[$step->value]),
        ));
    }

    /**
     * A prompt that fits any project, or null if this one names an account or has a token in it.
     */
    private static function general(Project $project, string $prompt): ?string
    {
        $prompt = (string) preg_replace(self::word($project->repository->name), Placeholder::Repository->written(), $prompt);

        return 1 === preg_match(self::word($project->repository->account), $prompt) || 1 === preg_match(self::TOKEN, $prompt) ? null : $prompt;
    }

    /**
     * Matches the name on its own, not as a part of a longer one.
     */
    private static function word(string $name): string
    {
        return '/(?<![\w-])'.preg_quote($name, '/').'(?![\w-])/i';
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    private function rows(int $projectId): array
    {
        return $this->database->select('SELECT step, agent, model, options, time_limit, prompt FROM step_setting WHERE project_id = :project', ['project' => $projectId]);
    }
}
