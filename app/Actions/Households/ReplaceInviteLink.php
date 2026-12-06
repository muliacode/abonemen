<?php

namespace App\Actions\Households;

use App\Exceptions\InviteException;
use App\Models\Invite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
            $invite->household->lockMembers();

            $invite = $invite->fresh();

            if ($invite === null || ! $invite->isPending()) {
                throw InviteException::unusable();
            }

            $token = Str::random(48);

            $invite->update([
                'token_hash' => Invite::hashToken($token),
                'expires_at' => now()->addDays(Invite::LIFETIME_DAYS),
            ]);

            return new CreatedInvite($invite, $token);
        });

        return $created->withEmailed($this->sendInvitation->handle($created));
    }
}
