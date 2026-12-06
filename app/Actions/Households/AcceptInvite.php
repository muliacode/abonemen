<?php

namespace App\Actions\Households;

use App\Exceptions\InviteException;
use App\Exceptions\MemberException;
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
        return DB::transaction(function () use ($token, $user, $nickname) {
            $invite = Invite::findByToken($token);

            if ($invite === null || ! $invite->isPending()) {
                throw InviteException::unusable();
            }

            // Held still, then read again: two people opening the same link cannot both join.
            $household = $invite->household;
            $household->lockMembers();
            $invite = $invite->fresh();

            if (! $invite->isPending()) {
                throw InviteException::unusable();
            }

            if (mb_strtolower(trim($user->email)) !== $invite->email) {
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
