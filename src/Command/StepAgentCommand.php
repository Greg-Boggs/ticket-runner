<?php

declare(strict_types=1);

namespace App\Command;

use App\Runner\AgentStep;
use App\Runner\StepSetting;
use App\Setup\Template;
use App\Storage\ProjectStore;
use App\Storage\StepSettingStore;
use App\T3\AgentChoice;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('step:agent', 'Choose who does a step')]
final readonly class StepAgentCommand
{
    public function __construct(private StepSettingStore $settings, private ProjectStore $projects, private Template $template)
    {
    }

    /**
     * @param list<string> $option
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project number')] int $project,
        #[Argument('The step')] AgentStep $step,
        #[Argument('The agent, as T3 names it')] string $agent,
        #[Argument('The model')] string $model,
        #[Option('A model option, such as effort=high')] array $option = [],
        #[Option('Time limit in minutes')] int $minutes = 120,
    ): int {
        $options = [];
        foreach ($option as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            if ('' === $name || '' === $value) {
                $io->error(\sprintf('"%s" is not an option like effort=high.', $pair));

                return Command::INVALID;
            }
            $options[$name] = $value;
        }
        if ($minutes < 1) {
            $io->error('The time limit must be at least a minute.');

            return Command::INVALID;
        }
        $this->settings->save($project, $step, new StepSetting(new AgentChoice($agent, $model, $options), $minutes * 60));
        $found = $this->projects->find($project);
        if (null !== $found) {
            $this->template->remember($found);
        }
        $io->success(\sprintf('%s will do the "%s" step with %s.', $agent, $step->value, $model));

        return Command::SUCCESS;
    }
}
