<?php

namespace App\Console\Commands;

use App\Actions\Payments\GenerateDuePayments as Generate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payments:generate-due')]
#[Description('Make the Due Payments of Households in Recorded mode, catching up on any days that were missed')]
class GenerateDuePayments extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(Generate $generate): int
    {
        $this->components->info("Made {$generate->handle()} Due Payment(s).");

        return self::SUCCESS;
    }
}
