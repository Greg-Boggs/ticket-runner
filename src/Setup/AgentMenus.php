<?php

declare(strict_types=1);

namespace App\Setup;

use App\Project\Project;
use App\Storage\ProjectStore;
use App\T3\AgentChoice;
use App\T3\ModelFile;
use App\T3\T3;
use App\T3\T3Exception;
use Psr\Clock\ClockInterface;

/**
 * The agents, models and efforts that you can choose from: what T3 names, as far as T3 says that you have it.
 *
 * @phpstan-type Agents array<string, array{name: string, first: string, models: array<string, array{name: string, isOlder: bool, efforts: list<string>}>}>
 */
final readonly class AgentMenus
{
    /** An agent can also change when you sign in somewhere else, and T3's file does not show that. */
    private const int KEEP_SECONDS = 24 * 60 * 60;

    /** No model is called this, so an agent that works answers that it does not have it. */
    private const string NO_MODEL = '?';

    public function __construct(private ProjectStore $projects, private ModelFile $file, private T3 $t3, private ClockInterface $clock)
    {
    }

    /**
     * @return Agents by the name that T3 uses. Empty if T3's file cannot be read
     *
     * @throws T3Exception
     */
    public function of(Project $project, bool $askAgain = false): array
    {
        $version = $this->file->version();
        if (null === $version) {
            return [];
        }
        $now = $this->clock->now()->getTimestamp();
        /** @var array{version: string, at: int, agents: Agents}|null $saved */
        $saved = json_decode($this->projects->agents($project->id) ?? 'null', true);
        if (!$askAgain && null !== $saved && $version === $saved['version'] && $now - $saved['at'] < self::KEEP_SECONDS) {
            return $saved['agents'];
        }

        $agents = $this->ask($project);
        // If nothing works, it is more likely to be about to change.
        if ([] !== $agents) {
            $this->projects->saveAgents($project->id, json_encode(['version' => $version, 'at' => $now, 'agents' => $agents], \JSON_THROW_ON_ERROR));
        }

        return $agents;
    }

    /**
     * @return Agents
     */
    private function ask(Project $project): array
    {
        $named = $this->file->agents();
        $answers = $this->t3->describe($project->folder, array_map(static fn (string $agent): array => [$agent, self::NO_MODEL], array_keys($named)));
        $questions = [];
        foreach (array_keys($named) as $at => $agent) {
            foreach ($answers[$at]->hasAgent ? $named[$agent]['models'] : [] as $model) {
                $questions[] = [$agent, $model['model'], $model];
            }
        }

        $agents = [];
        foreach ($this->t3->describe($project->folder, array_map(static fn (array $question): array => [$question[0], $question[1]], $questions)) as $at => $answer) {
            [$agent, $slug, $model] = $questions[$at];
            if (null === $answer->problem) {
                $agents[$agent] ??= ['name' => AgentChoice::name($agent), 'first' => $named[$agent]['first'], 'models' => []];
                $agents[$agent]['models'][$slug] = ['name' => $model['name'], 'isOlder' => $model['isOlder'], 'efforts' => $answer->efforts];
            }
        }

        return array_map(static function (array $agent): array {
            if (!isset($agent['models'][$agent['first']])) {
                $agent['first'] = (string) array_key_first($agent['models']);
            }

            return $agent;
        }, $agents);
    }
}
