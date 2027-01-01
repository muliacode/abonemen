<?php

namespace App\Actions\Protection;

use App\Exceptions\ProtectionException;
use App\Support\InstanceKeys;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use Closure;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Throwable;

/**
 * Wraps everything the master key protects again under a new master key, in one transaction (ADR 0030).
 *
 * What the master key wraps is the data key of every Household, the platform key and the blind index key, and the
 * key check, and the master key is sealed to the recovery key. No protected value is re-encrypted: each of them is
 * protected by a key that only changes its wrapping. Either everything is wrapped under the new key or nothing is, so
 * the old key stays valid until the new one is the only one the database knows.
 *
 * Used with the master key from the environment to rotate it, and with the one the recovery key gave back to move to a
 * fresh one. Safe to run again after a failure: a failed run changed nothing.
 */
class RotateMasterKey
{
    public function __construct(private KeyRing $ring, private KeyCustody $custody, private InstanceKeys $keys)
    {
        //
    }

    /**
     * @param  Closure(int): void|null  $progress  Called after each Household key is wrapped, with how many are done so far.
     *
     * @throws ProtectionException when the old key is not the one the install was made with, or nothing could be changed safely
     */
    public function handle(#[SensitiveParameter] string $oldMaster, #[SensitiveParameter] string $newMaster, bool $dryRun = false, ?Closure $progress = null): int
    {
        if (hash_equals($oldMaster, $newMaster)) {
            throw ProtectionException::rotationFailed();
        }

        DB::beginTransaction();

        try {
            // Read before anything is written: these are the values the new master key has to keep, and they are
            // derived from the old master key until the install has stored them.
            $platform = $this->ring->platformKeyUnder($oldMaster);
            $blindIndex = $this->ring->blindIndexKeyUnder($oldMaster);

            if (! $this->ring->matchesInstall($oldMaster)) {
                throw ProtectionException::wrongMasterKey();
            }

            $count = $this->rewrap($newMaster, $oldMaster, $platform, $blindIndex, $progress);

            $this->verify($newMaster, $count, $platform, $blindIndex);

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            $this->ring->flush();

            throw $e instanceof ProtectionException ? $e : ProtectionException::rotationFailed($e);
        }

        $this->ring->flush();

        return $count;
    }

    /**
     * @param  Closure(int): void|null  $progress
     */
    private function rewrap(string $newMaster, string $oldMaster, string $platform, string $blindIndex, ?Closure $progress): int
    {
        $done = 0;

        DB::table('households')->orderBy('id')->chunkById(100, function ($households) use ($oldMaster, $newMaster, $progress, &$done) {
            foreach ($households as $household) {
                $key = $this->ring->unwrapWith($oldMaster, $household->data_key);

                DB::table('households')->where('id', $household->id)->update(['data_key' => $this->ring->wrap($key, $newMaster)]);

                $done++;

                if ($progress !== null) {
                    $progress($done);
                }
            }
        });

        $this->keys->put(InstanceKeys::CHECK, $this->ring->makeKeyCheck($newMaster));
        $this->keys->put(InstanceKeys::PLATFORM, $this->ring->wrap($platform, $newMaster));
        $this->keys->put(InstanceKeys::BLIND_INDEX, $this->ring->wrap($blindIndex, $newMaster));
        $this->custody->resealRecoveryKey($newMaster);

        return $done;
    }

    /**
     * Read it all back with the new master key before keeping it: every Household key is the same key as before, and the
     * keys for sign-in data are unchanged, so nothing protected can have become unreadable.
     */
    private function verify(string $newMaster, int $count, string $platform, string $blindIndex): void
    {
        $this->ring->flush();

        $checked = 0;

        foreach (DB::table('households')->pluck('data_key') as $wrapped) {
            $this->ring->unwrapWith($newMaster, $wrapped);
            $checked++;
        }

        if ($checked !== $count || ! $this->ring->matchesInstall($newMaster)) {
            throw ProtectionException::rotationFailed();
        }

        // A Household made while this ran is still wrapped by the old key and fails the read above, so it is never left behind.
        if (! hash_equals($platform, $this->ring->platformKeyUnder($newMaster)) || ! hash_equals($blindIndex, $this->ring->blindIndexKeyUnder($newMaster))) {
            throw ProtectionException::rotationFailed();
        }
    }
}
