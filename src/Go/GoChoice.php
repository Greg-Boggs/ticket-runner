<?php

declare(strict_types=1);

namespace App\Go;

/**
 * What the button and the sentence under it say if you choose this stopping point.
 */
final readonly class GoChoice
{
    public function __construct(
        public StopAt $stopAt,
        public string $button,
        public string $sentence,
    ) {
    }
}
