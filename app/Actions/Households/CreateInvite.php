<?php

namespace App\Actions\Households;

use App\Enums\HouseholdRole;
use App\Exceptions\InviteException;
use App\Models\Household;
use App\Models\Invite;
use App\Models\Member;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateInvite
{
    public function __construct(private SendInvitation $sendInvitation)
    {
        //
    }

    /**
     * Invite one email address to the Household with a role, as a new Member or as the given unlinked one.
     *
     * Emails are stored protected, so the checks are made in memory with the Household's Members held still.
     *
     * @throws InviteException when the address already belongs to a Member here, already has a pending Invite, or the
     *                         chosen Member is not an unlinked Member of this Household without a pending Invite
     */
    public function handle(Household $household, User $owner, string $email, HouseholdRole $role, ?Member $member = null): CreatedInvite
    {
        $email = mb_strtolower(trim($email));

        $created = DB::transaction(function () use ($household, $owner, $email, $role, $member) {
            $household->lockMembers();

            $pending = Invite::where('household_id', $household->id)->pending()->get();

            $this->ensureAddressIsFree($household, $email, $pending);
            $this->ensureMemberIsFree($household, $member, $pending);

            $token = Str::random(48);

            $invite = Invite::create([
                'household_id' => $household->id,
                'email' => $email,
                'token_hash' => Invite::hashToken($token),
                'role' => $role,
                'member_id' => $member?->id,
                'invited_by_member_id' => $household->members()->where('user_id', $owner->id)->value('id'),
                'expires_at' => now()->addDays(Invite::LIFETIME_DAYS),
            ]);

            return new CreatedInvite($invite, $token);
        });

        return $created->withEmailed($this->sendInvitation->handle($created));
    }

    /**
     * @param  Collection<int, Invite>  $pending
     *
     * @throws InviteException
     */
    private function ensureAddressIsFree(Household $household, string $email, Collection $pending): void
    {
        $user = User::whereEmail($email)->first();

        if ($user?->belongsToHousehold($household)) {
            throw InviteException::alreadyMember();
        }

        if ($pending->contains(fn (Invite $invite) => $invite->email === $email)) {
            throw InviteException::alreadyInvited();
        }
    }

    /**
     * @param  Collection<int, Invite>  $pending
     *
     * @throws InviteException
     */
    private function ensureMemberIsFree(Household $household, ?Member $member, Collection $pending): void
    {
        if ($member === null) {
            return;
        }

        if ($member->household_id !== $household->id) {
            throw InviteException::memberUnknown();
        }

        if ($member->user_id !== null) {
            throw InviteException::memberLinked();
        }

        if ($pending->contains('member_id', $member->id)) {
            throw InviteException::memberTaken();
        }
    }
}
