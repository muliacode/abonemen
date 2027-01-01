<?php

namespace App\Console\Commands;

use App\Exceptions\ProtectionException;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\RecoveryKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('recovery-key:rotate {--force : Replace the recovery key without asking first}')]
#[Description('Make a new recovery key (the first one, or one to replace the old one, which then stops working)')]
class RotateRecoveryKey extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(KeyCustody $custody, KeyRing $ring, RecoveryKeys $recoveryKeys): int
    {
        if (! $custody->masterKeyWorks()) {
            $this->components->error(ProtectionException::wrongMasterKey()->getMessage().' A recovery key can only be made while the master key works.');

            return self::FAILURE;
        }

        if ($custody->hasRecoveryKey() && ! $this->option('force') && ! $this->confirm('This replaces your current recovery key, which then stops working. Go on?')) {
            return self::FAILURE;
        }

        $key = $recoveryKeys->make();

        $this->components->info('Your new recovery key is below. Write it down or save it somewhere safe, apart from the database and from your .env file. It is shown once and cannot be shown again.');
        $this->line($key->toString());

        foreach ($recoveryKeys->positionsToConfirm() as $position) {
            if (! $key->hasGroup($position, (string) $this->ask("To check that you saved it, type group {$position}"))) {
                $this->components->error('That is not the right group. Nothing was changed: the recovery key you had before still works. Run this again to get a new key.');

                return self::FAILURE;
            }
        }

        $custody->storeRecoveryKey($key, $ring->masterKey());

        $this->components->info('The recovery key is set up. Any earlier recovery key no longer works.');

        return self::SUCCESS;
    }
}
