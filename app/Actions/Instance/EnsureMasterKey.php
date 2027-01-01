<?php

namespace App\Actions\Instance;

use App\Exceptions\ProtectionException;
use App\Support\EnvironmentFile;
use App\Support\KeyCustody;
use App\Support\KeyRing;

/**
 * Makes sure a new install has a master key before the first Instance Admin is made, because their email is already
 * protected with it. Never makes one for an instance that holds protected data: a new key would make all of it
 * unreadable, so that is refused and explained (ADR 0030).
 */
class EnsureMasterKey
{
    private const SETTING = 'ABONEMEN_MASTER_KEY';

    public function __construct(private KeyRing $ring, private KeyCustody $custody)
    {
        //
    }

    /**
     * Whether the instance has no master key yet, so that setup will make one.
     */
    public function willMakeOne(): bool
    {
        return ! filled(config('protection.master_key'));
    }

    /**
     * Stop, with a message that says what to do, when setup cannot go on safely: a key that is not valid, a key that
     * does not match the data, or no key and data that a new one would lock.
     *
     * @throws ProtectionException
     */
    public function problem(): ?ProtectionException
    {
        if (! $this->willMakeOne()) {
            try {
                $this->ring->masterKey();
                $this->ring->assertMatchesInstall();
            } catch (ProtectionException $e) {
                return $e;
            }

            return null;
        }

        return $this->custody->protectedDataExists() ? ProtectionException::masterKeyCannotBeMade() : null;
    }

    /**
     * Make the master key and save it in .env, unless the instance already has one.
     *
     * @throws ProtectionException
     */
    public function handle(): void
    {
        if (($problem = $this->problem()) !== null) {
            throw $problem;
        }

        if (! $this->willMakeOne()) {
            return;
        }

        $key = KeyRing::formatMasterKey(random_bytes(32));

        if (EnvironmentFile::ofApp()->save(self::SETTING, $key, false) !== null) {
            throw ProtectionException::masterKeyNotSaved();
        }

        config(['protection.master_key' => $key]);

        $this->ring->flush();
    }
}
