<?php

namespace App\Support;

/**
 * Makes recovery keys, and chooses which of their groups are asked for back. Kept apart so that a test can hand out a
 * key it knows; nothing else changes how a key is made.
 */
class RecoveryKeys
{
    /** How many groups are typed back before a new key is kept. */
    public const CONFIRM_GROUPS = 3;

    public function make(): RecoveryKey
    {
        return RecoveryKey::make();
    }

    /**
     * The places, in order, of the groups to ask for. The check group at the end is never one of them.
     *
     * @return list<int>
     */
    public function positionsToConfirm(): array
    {
        return array_values(collect(range(1, RecoveryKey::KEY_GROUPS))->shuffle()->take(self::CONFIRM_GROUPS)->sort()->all());
    }
}
