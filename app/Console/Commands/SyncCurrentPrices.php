<?php

namespace App\Console\Commands;

use App\Actions\Subscriptions\SyncCurrentPrices as Sync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('subscriptions:sync-prices')]
#[Description('Copy the price valid today from each price history onto its Subscription, so a Price change starts on its day')]
class SyncCurrentPrices extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(Sync $sync): int
    {
        $this->components->info("Updated the price of {$sync->handle()} Subscription(s).");

        return self::SUCCESS;
    }
}
