<?php

declare(strict_types=1);

namespace App\Go;

use App\Storage\GoStore;

/**
 * What the Go button on a project's page says now.
 */
final readonly class SavedOrders implements Orders
{
    public function __construct(private GoStore $store, private int $projectId)
    {
    }

    public function mayGoOn(): bool
    {
        return $this->store->get($this->projectId)->going;
    }

    public function stopAt(): StopAt
    {
        return $this->store->get($this->projectId)->stopAt;
    }

    public function epic(): ?int
    {
        return $this->store->get($this->projectId)->epic;
    }

    public function ticket(): ?int
    {
        return $this->store->get($this->projectId)->ticket;
    }
}
