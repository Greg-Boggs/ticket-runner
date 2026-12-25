<?php

declare(strict_types=1);

namespace App\Runner;

use App\T3\AgentChoice;

final readonly class StepSetting
{
    /** In seconds. */
    public const int TIME_LIMIT = 7200;

    public function __construct(
        public AgentChoice $agent,
        /** In seconds. */
        public int $timeLimit = self::TIME_LIMIT,
    ) {
    }
}
