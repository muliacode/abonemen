<?php

namespace App\Support;

use App\Exceptions\ProtectionException;

/**
 * A recovery key that has been shown but not yet confirmed, kept in the session of the Instance Admin who is making it.
 *
 * It has to be there between showing the key and asking for a few of its groups back, because the server keeps no copy
 * of a recovery key. It is the only place one exists: confirming, starting over, and leaving the page all remove it, and
 * it is never written to a log (ADR 0030). The session is encrypted (SESSION_ENCRYPT).
 */
final class PendingRecoveryKey
{
    private const SESSION_KEY = 'recovery_key_pending';

    public function __construct(private RecoveryKeys $recoveryKeys)
    {
        //
    }

    /**
     * Make a new recovery key and keep it until it is confirmed, and ask for three of its groups.
     */
    public function start(): RecoveryKey
    {
        $key = $this->recoveryKeys->make();

        session()->put(self::SESSION_KEY, [
            'key' => $key->toString(),
            'positions' => $this->recoveryKeys->positionsToConfirm(),
        ]);

        return $key;
    }

    public function exists(): bool
    {
        return $this->read() !== null;
    }

    public function key(): ?RecoveryKey
    {
        $pending = $this->read();

        return $pending === null ? null : RecoveryKey::parse($pending['key']);
    }

    /**
     * The groups to type back, by their place in the key.
     *
     * @return list<int>
     */
    public function positions(): array
    {
        return $this->read()['positions'] ?? [];
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /**
     * @return array{key: string, positions: list<int>}|null
     */
    private function read(): ?array
    {
        $pending = session()->get(self::SESSION_KEY);

        if (! is_array($pending) || ! is_string($pending['key'] ?? null) || ! is_array($pending['positions'] ?? null)) {
            return null;
        }

        try {
            RecoveryKey::parse($pending['key']);
        } catch (ProtectionException) {
            $this->forget();

            return null;
        }

        return ['key' => $pending['key'], 'positions' => array_values(array_filter($pending['positions'], is_int(...)))];
    }
}
