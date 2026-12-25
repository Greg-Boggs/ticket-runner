<?php

declare(strict_types=1);

namespace App\T3;

/**
 * Who does a job. The user picks this for every step, so nothing here has a default.
 */
final readonly class AgentChoice
{
    /**
     * @param array<string, string> $options the model's own options, such as effort (Claude) or reasoningEffort (Codex)
     */
    public function __construct(
        public string $agent,
        public string $model,
        public array $options = [],
    ) {
    }

    public function effort(): ?string
    {
        return $this->options['effort'] ?? $this->options['reasoningEffort'] ?? null;
    }

    /**
     * T3 only has a technical name for an agent, such as claudeAgent.
     */
    public static function name(string $agent): string
    {
        return ucfirst(preg_replace('/(?<=.)Agent$/', '', $agent) ?? $agent);
    }

    /**
     * @return list<string>
     */
    public function arguments(): array
    {
        $arguments = ['--provider', $this->agent, '--model', $this->model];
        foreach ($this->options as $name => $value) {
            $arguments[] = '--option';
            $arguments[] = $name.'='.$value;
        }

        return $arguments;
    }
}
