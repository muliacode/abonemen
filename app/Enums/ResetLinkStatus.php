<?php

namespace App\Enums;

/**
 * Where a reset link stands, for the audit record. A word, never colour alone.
 */
enum ResetLinkStatus: string
{
    case Waiting = 'waiting';
    case Used = 'used';
    case Expired = 'expired';
    case Replaced = 'replaced';
    case Changed = 'changed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => __('Not used yet'),
            self::Used => __('Used'),
            self::Expired => __('Expired'),
            self::Replaced => __('Replaced by a newer link'),
            self::Changed => __('Stopped: password or email changed'),
        };
    }
}
