<?php

declare(strict_types=1);

namespace App\T3;

/**
 * What T3 says about one agent and model.
 */
final readonly class ModelAnswer
{
    /**
     * @param string|null  $problem      why it cannot be used
     * @param string|null  $effortOption what this model calls its effort option
     * @param list<string> $efforts
     */
    public function __construct(
        public bool $hasAgent,
        public ?string $problem = null,
        public ?string $effortOption = null,
        public array $efforts = [],
    ) {
    }

    /**
     * Why a choice with this agent and model would be turned down.
     */
    public function problemWith(AgentChoice $choice): ?string
    {
        $effort = $choice->effort();

        return $this->problem ?? (null === $effort || \in_array($effort, $this->efforts, true) ? null : \sprintf('%s has no effort "%s".', $choice->model, $effort));
    }
}
