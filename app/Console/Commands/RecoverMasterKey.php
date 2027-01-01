<?php

namespace App\Console\Commands;

use App\Exceptions\ProtectionException;
use App\Support\EnvironmentFile;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\RecoveryKey;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('master-key:recover {--write : Save the recovered key in the .env file instead of printing it} {--force : Recover even though the master key in the environment works}')]
#[Description('Get the master key back with the recovery key, when it was lost')]
class RecoverMasterKey extends Command
{
    private const SETTING = 'ABONEMEN_MASTER_KEY';

    /**
     * Execute the console command.
     */
    public function handle(KeyCustody $custody): int
    {
        if (! $custody->hasRecoveryKey()) {
            $this->components->error(ProtectionException::noRecoveryKey()->getMessage());

            return self::FAILURE;
        }

        if ($custody->masterKeyWorks() && ! $this->option('force')) {
            $this->components->info('The master key in the environment works, so there is nothing to recover.');

            return self::SUCCESS;
        }

        try {
            $master = $custody->recoverMasterKey(RecoveryKey::parse((string) $this->secret('Recovery key')));
        } catch (ProtectionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $key = KeyRing::formatMasterKey($master);

        if (! $this->option('write')) {
            $this->components->info('The master key is back. Set ABONEMEN_MASTER_KEY to the key below, and keep a copy somewhere safe, apart from the database.');
            $this->line($key);

            return self::SUCCESS;
        }

        if ((new EnvironmentFile($this->laravel->environmentFilePath()))->save(self::SETTING, $key, true) !== null) {
            $this->components->error('The master key could not be saved in .env. Run this again without --write to get it printed, and set ABONEMEN_MASTER_KEY yourself.');

            return self::FAILURE;
        }

        $this->components->info('The master key is back and saved in .env. If you think it may have been seen by someone else, change it with "php artisan master-key:rotate".');

        return self::SUCCESS;
    }
}
