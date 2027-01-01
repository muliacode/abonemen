<?php

namespace App\Console\Commands;

use App\Actions\Protection\RotateMasterKey as RotateMasterKeyAction;
use App\Exceptions\ProtectionException;
use App\Support\EnvironmentFile;
use App\Support\KeyRing;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('master-key:rotate {--backup-confirmed : Say that you have a fresh backup of the database and of the current master key} {--dry-run : Check that it can be done and show what it would change, changing nothing} {--write : Save the new key in the .env file instead of printing it} {--no-maintenance : Do not put the app into maintenance mode while the keys change}')]
#[Description('Change the master key: wrap every key it protects again under a new one, all or nothing')]
class RotateMasterKey extends Command
{
    private const SETTING = 'ABONEMEN_MASTER_KEY';

    /**
     * Execute the console command.
     */
    public function handle(RotateMasterKeyAction $rotate, KeyRing $ring): int
    {
        try {
            $old = $ring->masterKey();
        } catch (ProtectionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $ring->matchesInstall($old)) {
            $this->components->error(ProtectionException::wrongMasterKey()->getMessage().' If the original key is lost, "php artisan master-key:recover" gets it back with your recovery key.');

            return self::FAILURE;
        }

        $new = random_bytes(32);

        if ($this->option('dry-run')) {
            return $this->dryRun($rotate, $old, $new);
        }

        if (! $this->option('backup-confirmed')) {
            $this->components->error('Changing the master key needs a fresh backup first: of the database, and of the current master key. Make them, keep them apart, then run this again with --backup-confirmed.');

            return self::FAILURE;
        }

        $environment = new EnvironmentFile($this->laravel->environmentFilePath());

        // Found out now, while nothing has changed, not after the database has already moved to the new key.
        if ($this->option('write') && ! ($environment->isWritable() && $environment->has(self::SETTING))) {
            $this->components->error("The .env file at {$this->laravel->environmentFilePath()} cannot be written, or has no ABONEMEN_MASTER_KEY line to replace. Make it writable, or run this without --write to get the new key printed.");

            return self::FAILURE;
        }

        $stoppedTheApp = $this->stopTheApp();

        try {
            $count = $rotate->handle($old, $new);
        } catch (ProtectionException $e) {
            $this->startTheApp($stoppedTheApp);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        config(['protection.master_key' => KeyRing::formatMasterKey($new)]);

        return $this->deliver($environment, KeyRing::formatMasterKey($new), $count, $stoppedTheApp);
    }

    private function dryRun(RotateMasterKeyAction $rotate, string $old, string $new): int
    {
        try {
            $count = $rotate->handle($old, $new, dryRun: true);
        } catch (ProtectionException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Dry run: the keys of {$count} Households, the platform keys and the recovery key can be wrapped under a new master key. Nothing was changed.");

        return self::SUCCESS;
    }

    /**
     * Hand over the new key. The database is on it already, so the key must not be lost here.
     */
    private function deliver(EnvironmentFile $environment, string $key, int $count, bool $stoppedTheApp): int
    {
        if ($this->option('write')) {
            if ($environment->save(self::SETTING, $key, true) !== null) {
                $this->components->error('The keys were changed, but the new master key could not be saved in .env. Set ABONEMEN_MASTER_KEY to the key below yourself. The app stays in maintenance mode until you do; then run "php artisan up". Keep it safe: it is the only copy.');
                $this->line($key);

                return self::FAILURE;
            }

            $this->startTheApp($stoppedTheApp);
            $this->components->info("The master key was changed and saved in .env. The keys of {$count} Households were wrapped under it. Keep a copy of the new key somewhere safe, apart from the database, and restart any queue worker so that it reads the new key.");

            return self::SUCCESS;
        }

        $this->components->info("The keys of {$count} Households were wrapped under a new master key. Set ABONEMEN_MASTER_KEY to the key below, and keep a copy somewhere safe, apart from the database. Until you do, the app cannot read its data".($stoppedTheApp ? ', so it stays in maintenance mode: run "php artisan up" afterwards.' : '.'));
        $this->line($key);

        return self::SUCCESS;
    }

    /**
     * Put the app into maintenance mode while keys change, so that nothing is saved under a key that is about to go.
     */
    private function stopTheApp(): bool
    {
        if ($this->option('no-maintenance') || $this->laravel->isDownForMaintenance()) {
            return false;
        }

        $this->callSilently('down');

        return true;
    }

    private function startTheApp(bool $stoppedTheApp): void
    {
        if ($stoppedTheApp) {
            $this->callSilently('up');
        }
    }
}
