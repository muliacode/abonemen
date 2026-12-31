<?php

namespace App\Support;

use App\Data\ReminderRecipient;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\Member;
use App\Models\User;

/**
 * Who in a Household may be sent Reminders: every Member who has a User with a verified email address, as the facts
 * Reminders needs of them.
 *
 * Whether each is told of a given Subscription is not decided here but in `Reminders` (Owners: all of them; others: the
 * ones their Member holds).
 */
class ReminderAudience
{
    /**
     * @return list<ReminderRecipient>
     */
    public function of(Household $household): array
    {
        $recipients = [];

        $members = $household->members()->whereNotNull('user_id')->with('user')->get();

        foreach ($members as $member) {
            /** @var Member $member */
            $user = $member->user;

            // Household data goes only to an address its owner has proven is theirs: a mistyped one must not receive it.
            if ($user === null || ! $user->hasVerifiedEmail() || $this->hasTurnedRemindersOff($user, $household)) {
                continue;
            }

            $recipients[] = new ReminderRecipient($user->getKey(), $user->householdRole($household) === HouseholdRole::Owner, $member->getKey());
        }

        return $recipients;
    }

    /**
     * Whether the User has asked not to be sent Reminders.
     *
     * This is the seam for personal Reminder settings and Follows (#25): they answer here, and nothing else in the
     * sending changes. Until they exist nobody has asked, so everybody who qualifies is told.
     */
    private function hasTurnedRemindersOff(User $user, Household $household): bool
    {
        return false;
    }
}
