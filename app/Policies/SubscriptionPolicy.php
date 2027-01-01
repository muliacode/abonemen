<?php

namespace App\Policies;

use App\Enums\HouseholdPermission;
use App\Enums\PermissionScope;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;

/**
 * Who may do what with a Household's Subscriptions. Every ability follows the scope of an existing permission
 * (data.read, data.write), so the Contributor role, which holds data.write only for its own Subscriptions, needs
 * no change here: it is a role with other scopes. What a role may read is Subscription::scopeReadableBy, which also
 * applies Visibility.
 */
class SubscriptionPolicy
{
    /**
     * Determine whether the user can see the Household's Subscription list. The list itself shows only what they may read
     * (see Subscription::scopeReadableBy).
     */
    public function viewAny(User $user, Household $household): bool
    {
        return $user->householdPermissionScopes($household, HouseholdPermission::ReadData) !== [];
    }

    /**
     * Determine whether the user can read the Subscription.
     *
     * It asks the same scope as every list (Subscription::scopeReadableBy), so that Visibility is decided in one place: a
     * page and a list cannot disagree about what a Viewer or a Contributor may see.
     */
    public function view(User $user, Subscription $subscription): bool
    {
        return Subscription::query()->whereKey($subscription->getKey())->readableBy($user, $subscription->household)->exists();
    }

    /**
     * Determine whether the user reads every Subscription of the Household, Restricted ones included. It is the permission to
     * see Restricted Subscriptions (ADR 0002): what a view that covers less says so by, "Showing the subscriptions you can see".
     */
    public function viewEverything(User $user, Household $household): bool
    {
        return Subscription::everythingIsReadableBy($user, $household);
    }

    /**
     * Determine whether the user can change who may see the Subscription.
     *
     * It is changing the Subscription, so it follows the same scope as update: an Owner or an Editor on any, and a Contributor
     * on the ones they hold. A Viewer cannot.
     */
    public function changeVisibility(User $user, Subscription $subscription): bool
    {
        return $this->update($user, $subscription);
    }

    /**
     * Determine whether the user can add a Subscription to the Household.
     */
    public function create(User $user, Household $household): bool
    {
        return $user->householdPermissionScopes($household, HouseholdPermission::WriteData) !== [];
    }

    /**
     * Determine whether the user can change the Subscription.
     */
    public function update(User $user, Subscription $subscription): bool
    {
        $scopes = $user->householdPermissionScopes($subscription->household, HouseholdPermission::WriteData);

        return $this->reaches($scopes, $user, $subscription, [PermissionScope::All]);
    }

    /**
     * Determine whether the user can delete the Subscription for good.
     *
     * Deleting rewrites history, so it is a permission of its own on top of being able to change the Subscription: a
     * Contributor holds it only when an Owner switched it on for the Household, and only for what they hold.
     */
    public function delete(User $user, Subscription $subscription): bool
    {
        $scopes = $user->householdPermissionScopes($subscription->household, HouseholdPermission::DeleteData);

        return $this->update($user, $subscription) && $this->reaches($scopes, $user, $subscription, [PermissionScope::All]);
    }

    /**
     * Determine whether the user can move the Subscription through its lifecycle: pause, cancel, end, resume or undo a
     * cancellation. It is changing the Subscription, so it follows the same scope as update.
     */
    public function changeLifecycle(User $user, Subscription $subscription): bool
    {
        return $this->update($user, $subscription);
    }

    /**
     * Determine whether the user can confirm the Subscription's Payments in Recorded mode: mark them as Paid, Skipped or
     * Due again. It is changing what is recorded about the Subscription, so it follows the same scope as update: an Owner or
     * an Editor, and a Contributor for the Subscriptions they hold. A Viewer cannot.
     */
    public function confirmPayment(User $user, Subscription $subscription): bool
    {
        return $this->update($user, $subscription);
    }

    /**
     * Determine whether the user can copy the Subscription into a new one: they must be able to change it, which takes
     * reading it, and to add one.
     *
     * Copying carries its details (name, price, notes, web address) into a Subscription of the user's own, so a role that
     * changes only the Subscriptions it holds copies only those, however much else it may read.
     */
    public function copy(User $user, Subscription $subscription): bool
    {
        return $this->view($user, $subscription)
            && $this->update($user, $subscription)
            && $this->create($user, $subscription->household);
    }

    /**
     * Determine whether the user can choose any Member as the Holder, when adding or changing a Subscription.
     *
     * It has its own ability so that a role that changes only its own Subscriptions cannot hand them to someone else.
     */
    public function assignHolder(User $user, Household $household): bool
    {
        return $user->hasHouseholdPermission($household, HouseholdPermission::WriteData, PermissionScope::All);
    }

    /**
     * Whether one of the scopes reaches the Subscription: one of the given "everything" scopes, or Own when they hold it.
     *
     * @param  list<PermissionScope>  $scopes
     * @param  list<PermissionScope>  $everything
     */
    private function reaches(array $scopes, User $user, Subscription $subscription, array $everything): bool
    {
        foreach ($everything as $scope) {
            if (in_array($scope, $scopes, true)) {
                return true;
            }
        }

        return in_array(PermissionScope::Own, $scopes, true) && $subscription->isHeldBy($user);
    }
}
