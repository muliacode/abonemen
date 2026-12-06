<?php

namespace App\Console\Commands;

use App\Models\Invite;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('invites:prune')]
#[Description('Remove Invites that stopped being pending more than 30 days ago')]
class PruneInvites extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // An Invite stops being pending when it is used, revoked or, failing both, expires.
        $removed = Invite::query()
            ->whereRaw('coalesce(accepted_at, revoked_at, expires_at) < ?', [now()->subDays(Invite::KEEP_DAYS)])
            ->delete();

        $this->components->info("Removed {$removed} old invite(s).");

        return self::SUCCESS;
    }
}
