<?php

namespace App\Console\Commands;

use App\Actions\Subscriptions\RollCommitmentsForward;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('subscriptions:roll-commitments')]
#[Description('Roll Commitments that have ended on to their next term, when they have a renewal length')]
class RollCommitments extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(RollCommitmentsForward $roll): int
    {
        $this->components->info("Rolled {$roll->handle()} Commitment(s) forward.");

        return self::SUCCESS;
    }
}
