<?php

namespace App\Actions\Households;

use App\Exceptions\InviteException;
use App\Models\Household;
use App\Models\Invite;
use Illuminate\Support\Facades\DB;

class ReplaceInviteLink
{
    public function __construct(private SendInvitation $sendInvitation)
    {
        //
    }

    /**
     * Give a pending Invite a new link, which starts its seven days again. The old link stops working at once, and the
     * new one is emailed when the Household's email Connection is on.
     *
     * Only a hash of the link is kept, so an Owner who lost it cannot read it back: this is how they get another.
     *
     * @throws InviteException when the Invite is no longer pending
     */
    public function handle(Invite $invite): CreatedInvite
    {
        $created = DB::transaction(function () use ($invite) {
            Household::lockMembersOf($invite->household_id);

            $invite = Invite::find($invite->id);

            if ($invite === null || ! $invite->isPending()) {
                throw InviteException::unusable();
            }

            $token = Invite::newToken();

            $invite->update([
                'token_hash' => Invite::hashToken($token),
                'expires_at' => Invite::expiryFromNow(),
            ]);

            return new CreatedInvite($invite, $token);
        });

        return $created->withEmailed($this->sendInvitation->handle($created));
    }
}
