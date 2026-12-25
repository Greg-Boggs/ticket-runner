<?php

declare(strict_types=1);

namespace App\Go;

/**
 * For the commands, which run until they are done.
 */
final readonly class FixedOrders implements Orders
{
    public function __construct(private StopAt $stopAt)
    {
    }

    public function mayGoOn(): bool
    {
        return true;
    }

    public function stopAt(): StopAt
    {
        return $this->stopAt;
    }

    public function epic(): ?int
    {
        return null;
    }

    public function ticket(): ?int
    {
        return null;
    }
}
