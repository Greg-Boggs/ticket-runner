<?php

declare(strict_types=1);

namespace App\T3;

/**
 * T3's permission modes, under the names that T3 shows.
 */
enum PermissionMode: string
{
    case Supervised = 'approval-required';
    case AutoAcceptEdits = 'auto-accept-edits';
    case Auto = 'auto';
    case FullAccess = 'full-access';

    public function label(): string
    {
        return match ($this) {
            self::Supervised => 'Supervised',
            self::AutoAcceptEdits => 'Auto-accept edits',
            self::Auto => 'Auto',
            self::FullAccess => 'Full access',
        };
    }

    public function meaning(): string
    {
        return match ($this) {
            self::Supervised => 'Agents ask before every command and every change to a file. Each time, the ticket is stuck until you answer in its chat. That makes this mode a poor fit for work without you.',
            self::AutoAcceptEdits => 'Agents change files without asking, but ask before they run commands. Each time, the ticket is stuck until you answer in its chat. That makes this mode a poor fit for work without you.',
            self::Auto => 'Agents do routine things without asking, and ask about the rest. When one asks, the ticket is stuck until you answer in its chat.',
            self::FullAccess => 'Agents change files and run any command without asking you.',
        };
    }
}
