<?php

namespace App\Support;

use App\Exceptions\ProtectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SensitiveParameter;
use Throwable;

/**
 * Looks after the keys an instance keeps in its database: the key check, the platform keys and the recovery key.
 * The master key itself stays in the environment (ADR 0005, 0030).
 */
final class KeyCustody
{
    public function __construct(private InstanceKeys $keys, private KeyRing $ring)
    {
        //
    }

    /**
     * Whether the instance already holds data that a new master key would make unreadable.
     */
    public function protectedDataExists(): bool
    {
        try {
            foreach (['households', 'users'] as $table) {
                if (Schema::hasTable($table) && DB::table($table)->exists()) {
                    return true;
                }
            }
        } catch (Throwable) {
            // No database to look in yet: nothing is protected.
        }

        return false;
    }

    /**
     * Store the key check and the platform keys under the given master key, for an install that has not got them.
     * Safe to repeat: what is stored is left alone. Nothing is stored unless the master key is the install's own.
     *
     * @throws ProtectionException when the master key is not the one the install was made with
     */
    public function provision(#[SensitiveParameter] string $master): void
    {
        $this->assertOwnMasterKey($master);

        DB::transaction(function () use ($master) {
            if ($this->keys->get(InstanceKeys::CHECK) === null) {
                $this->keys->put(InstanceKeys::CHECK, $this->ring->makeKeyCheck($master));
            }

            if ($this->keys->get(InstanceKeys::PLATFORM) === null) {
                $this->keys->put(InstanceKeys::PLATFORM, $this->ring->wrap($this->ring->platformKeyUnder($master), $master));
            }

            if ($this->keys->get(InstanceKeys::BLIND_INDEX) === null) {
                $this->keys->put(InstanceKeys::BLIND_INDEX, $this->ring->wrap($this->ring->blindIndexKeyUnder($master), $master));
            }
        });
    }

    /**
     * Give an install that was made before the key check existed its check and stored keys, when there is nothing to
     * decide: it holds data and the master key in the environment opens it. Otherwise nothing is done, so that
     * migrating never fails over keys.
     */
    public function adoptExistingInstall(): void
    {
        try {
            if ($this->protectedDataExists()) {
                $this->provision($this->ring->masterKey());
            }
        } catch (ProtectionException) {
            // A missing or wrong key is reported where it is used. Migrating goes on.
        }
    }

    /**
     * Whether the master key in the environment is the one the install was made with.
     */
    public function masterKeyWorks(): bool
    {
        try {
            return $this->ring->matchesInstall($this->ring->masterKey());
        } catch (ProtectionException) {
            return false;
        }
    }

    public function hasRecoveryKey(): bool
    {
        return $this->keys->get(InstanceKeys::RECOVERY_PUBLIC) !== null && $this->keys->get(InstanceKeys::RECOVERY_SEALED) !== null;
    }

    /**
     * Whether a new install still has to back up its recovery key before its Instance Admin can go on.
     */
    public function recoveryKeyIsRequired(): bool
    {
        return $this->keys->get(InstanceKeys::RECOVERY_REQUIRED) === '1';
    }

    public function requireRecoveryKey(): void
    {
        $this->keys->put(InstanceKeys::RECOVERY_REQUIRED, '1');
    }

    /**
     * Keep what is needed to use the recovery key later, and nothing that could read it: its public half, and the
     * master key sealed to that. A recovery key that was there before stops working.
     */
    public function storeRecoveryKey(RecoveryKey $recoveryKey, #[SensitiveParameter] string $master): void
    {
        $this->provision($master);

        DB::transaction(function () use ($recoveryKey, $master) {
            $this->keys->put(InstanceKeys::RECOVERY_PUBLIC, base64_encode($recoveryKey->publicKey()));
            $this->keys->put(InstanceKeys::RECOVERY_SEALED, base64_encode(RecoveryKey::seal($master, $recoveryKey->publicKey())));
            $this->keys->forget(InstanceKeys::RECOVERY_REQUIRED);
        });
    }

    /**
     * Seal a new master key to the recovery key already in place, so that the same recovery key keeps working.
     * Needs no secret: it is sealed to the public half. Does nothing when there is no recovery key.
     */
    public function resealRecoveryKey(#[SensitiveParameter] string $master): void
    {
        $public = $this->recoveryPublicKey();

        if ($public !== null) {
            $this->keys->put(InstanceKeys::RECOVERY_SEALED, base64_encode(RecoveryKey::seal($master, $public)));
        }
    }

    /**
     * Get the master key back with the recovery key.
     *
     * @throws ProtectionException when there is no recovery key, or this one does not belong to the instance
     */
    public function recoverMasterKey(RecoveryKey $recoveryKey): string
    {
        $public = $this->recoveryPublicKey();
        $sealed = $this->keys->get(InstanceKeys::RECOVERY_SEALED);

        if ($public === null || $sealed === null) {
            throw ProtectionException::noRecoveryKey();
        }

        $sealed = base64_decode($sealed, true);

        if (! hash_equals($public, $recoveryKey->publicKey()) || $sealed === false) {
            throw ProtectionException::wrongRecoveryKey();
        }

        $master = $recoveryKey->open($sealed);

        if ($master === null || ! $this->ring->matchesInstall($master)) {
            throw ProtectionException::wrongRecoveryKey();
        }

        return $master;
    }

    /**
     * The public half of the recovery key, or null when there is none.
     */
    private function recoveryPublicKey(): ?string
    {
        $public = $this->keys->get(InstanceKeys::RECOVERY_PUBLIC);
        $public = $public === null ? false : base64_decode($public, true);

        return $public === false ? null : $public;
    }

    /**
     * @throws ProtectionException
     */
    private function assertOwnMasterKey(#[SensitiveParameter] string $master): void
    {
        if (! $this->ring->matchesInstall($master)) {
            throw ProtectionException::wrongMasterKey();
        }

        // Without a key check, the key has to open what the install already holds: a Household, and a User.
        if ($this->keys->get(InstanceKeys::CHECK) === null) {
            $wrapped = Schema::hasTable('households') ? DB::table('households')->orderBy('id')->value('data_key') : null;

            if (is_string($wrapped)) {
                $this->ring->unwrapWith($master, $wrapped);
            }

            $email = Schema::hasTable('users') ? DB::table('users')->orderBy('id')->value('email') : null;

            if (is_string($email)) {
                try {
                    $this->ring->open($email, $this->ring->platformKeyUnder($master));
                } catch (ProtectionException) {
                    throw ProtectionException::wrongMasterKey();
                }
            }
        }
    }
}
