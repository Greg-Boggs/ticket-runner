<?php

declare(strict_types=1);

namespace App\T3;

enum ThreadStatus: string
{
    case Idle = 'idle';
    case Preparing = 'preparing';
    case Queued = 'queued';
    case Starting = 'starting';
    case Running = 'running';
    case Waiting = 'waiting';
    case Completed = 'completed';
    case Interrupted = 'interrupted';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case RolledBack = 'rolled_back';

    public function isWorking(): bool
    {
        return match ($this) {
            self::Preparing, self::Queued, self::Starting, self::Running, self::Waiting => true,
            default => false,
        };
    }
}
