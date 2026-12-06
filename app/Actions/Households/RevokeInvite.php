<?php

namespace App\Actions\Households;

use App\Models\Invite;
use Illuminate\Support\Facades\DB;

class RevokeInvite
{
    /**
     * Withdraw an Invite so that its link no longer works. An Invite that is not pending is left as it is.
     */
    public function handle(Invite $invite): void
    {
        DB::transaction(function () use ($invite) {
            $invite->household->lockMembers();

            $invite = $invite->fresh();

            if ($invite !== null && $invite->isPending()) {
                $invite->update(['revoked_at' => now()]);
            }
        });
    }
}
