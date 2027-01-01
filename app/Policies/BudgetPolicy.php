<?php

namespace App\Policies;

use App\Enums\BudgetScope;
use App\Enums\HouseholdPermission;
use App\Enums\PermissionScope;
use App\Models\Budget;
use App\Models\Household;
use App\Models\User;

/**
 * Who may see and set a Household's Budgets (ADR 0024).
 *
 * Nothing here is a new permission. Whoever may change all of the Household's data (the Owner and the Editor) manages
 * the Budgets and sees every one, exactly as they see every Subscription (ADR 0002). Everyone else sees only the Budget
 * of the Member their own User is signed in as, and cannot change it. A Viewer or a Contributor therefore never sees a
 * Household or Category figure that was worked out from Subscriptions they cannot see.
 *
 * Budget::scopeVisibleTo applies the same rule to a list.
 */
class BudgetPolicy
{
    /**
     * Determine whether the user can open the Budgets page: they manage the Budgets, or a Budget is set for their Member.
     */
    public function viewAny(User $user, Household $household): bool
    {
        return $this->manage($user, $household)
            || Budget::query()->visibleTo($user, $household)->exists();
    }

    /**
     * Determine whether the user can see the Budget.
     */
    public function view(User $user, Budget $budget): bool
    {
        if ($this->manage($user, $budget->household)) {
            return true;
        }

        return $budget->scope === BudgetScope::Member
            && $budget->member_id !== null
            && $user->members()->whereKey($budget->member_id)->where('household_id', $budget->household_id)->exists();
    }

    /**
     * Determine whether the user can add a Budget to the Household.
     */
    public function create(User $user, Household $household): bool
    {
        return $this->manage($user, $household);
    }

    /**
     * Determine whether the user can change the Budget's amount.
     */
    public function update(User $user, Budget $budget): bool
    {
        return $this->manage($user, $budget->household);
    }

    /**
     * Determine whether the user can delete the Budget.
     */
    public function delete(User $user, Budget $budget): bool
    {
        return $this->update($user, $budget);
    }

    /**
     * Whether the user may change all of the Household's data, which is what it takes to manage its Budgets.
     */
    private function manage(User $user, Household $household): bool
    {
        return $user->hasHouseholdPermission($household, HouseholdPermission::WriteData, PermissionScope::All);
    }
}
