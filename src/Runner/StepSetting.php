<?php

declare(strict_types=1);

namespace App\Runner;

use App\T3\AgentChoice;

final readonly class StepSetting
{
    public function __construct(
        public AgentChoice $agent,
        /** In seconds. */
        public int $timeLimit = 7200,
    ) {
    }
}
