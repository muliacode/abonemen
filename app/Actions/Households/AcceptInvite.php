<?php

namespace App\Actions\Households;

use App\Exceptions\InviteException;
use App\Exceptions\MemberException;
use App\Models\Household;
use App\Models\Invite;
use App\Models\Member;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AcceptInvite
{
    public function __construct(private AddUserToHousehold $addUser, private LinkUserToMember $linkUser)
    {
        //
    }

    /**
     * The User joins the Household the link belongs to, through exactly one Member and with the Invite's role.
     *
     * The Invite decides which Member: the one the Owner chose, or a new one carrying the User's name. A nickname
     * is only for that new Member, and is needed only when its label is taken.
     *
     * @throws InviteException when the link cannot be used, belongs to another address, or the address is unverified
     * @throws MemberException when a new Member's label is taken, so a nickname is needed
     */
    public function handle(string $token, User $user, ?string $nickname = null): Member
    {
        // Found before the transaction, so that nothing read here fixes the transaction's view of the data.
        $found = Invite::findPendingByToken($token) ?? throw InviteException::unusable();

        return DB::transaction(function () use ($found, $token, $user, $nickname) {
            // Held still first, then read again: two requests with the same link, or a link replaced while this one
            // waited, cannot both get through. Nothing is read before the lock is taken.
            $household = Household::lockMembersOf($found->household_id);
            $invite = Invite::find($found->id);

            if ($invite === null || ! $invite->isPending() || ! $invite->hasToken($token)) {
                throw InviteException::unusable();
            }

            if (! $invite->isFor($user)) {
                throw InviteException::emailMismatch();
            }

            if (! $user->hasVerifiedEmail()) {
                throw InviteException::unverified();
            }

            if ($user->belongsToHousehold($household)) {
                throw InviteException::alreadyJoined();
            }

            $member = $invite->member_id === null
                ? $this->addUser->handle($household, $user, $invite->role, $nickname)
                : $this->linkUser->handle($invite->member, $user, $invite->role);

            $invite->update(['accepted_at' => now()]);
            $user->switchHousehold($household);

            return $member;
        });
    }
}
