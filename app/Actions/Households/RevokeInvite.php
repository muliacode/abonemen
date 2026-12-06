<?php

namespace App\Actions\Households;

use App\Models\Household;
use App\Models\Invite;
use Illuminate\Support\Facades\DB;

class RevokeInvite
{
    /**
     * Revoke an Invite so that its link no longer works. An Invite that is not pending is left as it is.
     */
    public function handle(Invite $invite): void
    {
        DB::transaction(function () use ($invite) {
            Household::lockMembersOf($invite->household_id);

            $invite = Invite::find($invite->id);

            if ($invite?->isPending()) {
                $invite->update(['revoked_at' => now()]);
            }
        });
    }
}
