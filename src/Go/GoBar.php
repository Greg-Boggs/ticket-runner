<?php

declare(strict_types=1);

namespace App\Go;

/**
 * Everything the page needs to show the Go button. The page decides nothing itself.
 */
final readonly class GoBar
{
    /**
     * @param list<GoChoice> $choices
     */
    public function __construct(
        public bool $isGoing,
        public bool $isOn,
        public StopAt $stopAt,
        public array $choices,
        public string $token,
    ) {
    }

    public function choice(StopAt $stopAt): GoChoice
    {
        foreach ($this->choices as $choice) {
            if ($choice->stopAt === $stopAt) {
                return $choice;
            }
        }
        throw new \LogicException('Every stopping point has a choice.');
    }
}
