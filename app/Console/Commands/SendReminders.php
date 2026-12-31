<?php

namespace App\Console\Commands;

use App\Actions\Reminders\SendReminders as Send;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reminders:send')]
#[Description('Email the Reminders that are due, once each, to Households whose email connection is on')]
class SendReminders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(Send $send): int
    {
        $this->components->info("Sent {$send->handle()} Reminder(s).");

        return self::SUCCESS;
    }
}
