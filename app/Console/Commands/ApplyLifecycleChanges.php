<?php

namespace App\Console\Commands;

use App\Support\SubscriptionLifecycle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('subscriptions:apply-lifecycle')]
#[Description('Resume Paused Subscriptions whose resume date has come, and end Cancelled ones whose "ends on" date has come')]
class ApplyLifecycleChanges extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SubscriptionLifecycle $lifecycle): int
    {
        $this->components->info("Moved {$lifecycle->applyDue()} Subscription(s) on to their next status.");

        return self::SUCCESS;
    }
}
