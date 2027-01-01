<?php

namespace App\Actions\Subscriptions;

use App\Data\VisibilityChoice;
use App\Enums\HouseholdRole;
use App\Enums\Visibility;
use App\Models\Subscription;
use App\Models\VisibilityGrant;
use Illuminate\Support\Facades\DB;

/**
 * The one place the Visibility of a Subscription is set, and who a Restricted one is shared with (ADR 0029).
 *
 * Who may ask is the policy's business (SubscriptionPolicy::changeVisibility); what may be asked is decided here, so that no
 * caller can share a Subscription with someone outside its Household or with a role that already sees everything.
 */
class ChangeVisibility
{
    public function handle(Subscription $subscription, VisibilityChoice $choice): void
    {
        DB::transaction(function () use ($subscription, $choice) {
            if ($subscription->visibility !== $choice->visibility) {
                $subscription->forceFill(['visibility' => $choice->visibility])->save();
            }

            $this->share($subscription, $choice);
        });
    }

    /**
     * Make the Subscription's list of shares exactly what the choice asks for: nothing unless it is Restricted.
     */
    private function share(Subscription $subscription, VisibilityChoice $choice): void
    {
        $users = $choice->visibility === Visibility::Restricted ? $this->usersOfTheHousehold($subscription, $choice->userIds) : [];
        $roles = $choice->visibility === Visibility::Restricted ? $this->rolesThatAreNarrowed($choice->roles) : [];

        $grants = VisibilityGrant::query()->where('subscription_id', $subscription->getKey())->get();

        $grants->filter(fn (VisibilityGrant $grant) => $grant->user_id !== null
            ? ! in_array($grant->user_id, $users, true)
            : ! in_array($grant->role, $roles, true))
            ->each->delete();

        foreach (array_diff($users, $grants->pluck('user_id')->filter()->all()) as $userId) {
            $this->add($subscription, userId: $userId);
        }

        foreach (array_diff($roles, $grants->pluck('role')->filter()->all()) as $role) {
            $this->add($subscription, role: $role);
        }
    }

    private function add(Subscription $subscription, ?int $userId = null, ?string $role = null): void
    {
        VisibilityGrant::create([
            'household_id' => $subscription->household_id,
            'subscription_id' => $subscription->getKey(),
            'user_id' => $userId,
            'role' => $role,
        ]);
    }

    /**
     * Keep the Users who are Members of the Subscription's Household: anyone else is left out, never shared with.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function usersOfTheHousehold(Subscription $subscription, array $userIds): array
    {
        return array_values(array_unique(array_map(
            intval(...),
            $subscription->household->members()->whereIn('user_id', $userIds)->pluck('user_id')->all(),
        )));
    }

    /**
     * Keep the roles Visibility can narrow: one that already sees everything needs no share.
     *
     * @param  list<HouseholdRole>  $roles
     * @return list<string>
     */
    private function rolesThatAreNarrowed(array $roles): array
    {
        return array_values(array_unique(array_map(
            fn (HouseholdRole $role) => $role->value,
            array_filter($roles, fn (HouseholdRole $role) => in_array($role, HouseholdRole::narrowedByVisibility(), true)),
        )));
    }
}
