<?php

namespace App\Console\Commands;

use App\Actions\Subscriptions\AdvanceNextPaymentDates as Advance;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('subscriptions:advance-dates')]
#[Description('Move the next payment date of Subscriptions whose date has passed on to the next one')]
class AdvanceNextPaymentDates extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(Advance $advance): int
    {
        $this->components->info("Moved the next payment date of {$advance->handle()} Subscription(s).");

        return self::SUCCESS;
    }
}
