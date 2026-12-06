<?php

namespace App\Actions\Households;

use App\Enums\HouseholdRole;
use App\Exceptions\InviteException;
use App\Models\Household;
use App\Models\Member;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LinkUserToMember
{
    /**
     * Make an existing Member that nobody signs in as the User's, with the given role.
     *
     * The Member keeps its name and nickname.
     *
     * @throws InviteException when the Member already has a User
     */
    public function handle(Member $member, User $user, HouseholdRole $role): Member
    {
        return DB::transaction(function () use ($member, $user, $role) {
            $household = Household::lockMembersOf($member->household_id);

            if (Member::find($member->id)?->user_id !== null) {
                throw InviteException::unusable();
            }

            $member->update(['user_id' => $user->id]);
            $user->assignHouseholdRole($household, $role);

            return $member;
        });
    }
}
