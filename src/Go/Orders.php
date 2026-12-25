<?php

declare(strict_types=1);

namespace App\Go;

/**
 * What you want from the runner. It asks again before every step, because you can change your mind while it works.
 */
interface Orders
{
    /** False once you press Pause. The current step is finished first. */
    public function mayGoOn(): bool;

    public function stopAt(): StopAt;

    /** The epic to finish if the runner is to stop at the end of one. Zero stands for the tickets without an epic. */
    public function epic(): ?int;
}
