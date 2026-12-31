<?php

namespace App\Policies;

use App\Enums\HouseholdPermission;
use App\Enums\PermissionScope;
use App\Models\Household;
use App\Models\User;

class HouseholdPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Household $household): bool
    {
        return $user->belongsToHousehold($household);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can manage the household itself.
     */
    public function update(User $user, Household $household): bool
    {
        return $user->hasHouseholdPermission($household, HouseholdPermission::ManageHousehold);
    }

    /**
     * Determine whether the user can manage the household's Members: add, rename, change a User's role and remove.
     *
     * Today that is whoever can manage the household. It has its own ability so that a role can be given one without
     * the other later, without touching any check.
     */
    public function manageMembers(User $user, Household $household): bool
    {
        return $user->hasHouseholdPermission($household, HouseholdPermission::ManageHousehold);
    }

    /**
     * Determine whether the user can read the household's data, at any scope.
     */
    public function readData(User $user, Household $household): bool
    {
        return $user->householdPermissionScopes($household, HouseholdPermission::ReadData) !== [];
    }

    /**
     * Determine whether the user can change the household's data, at any scope.
     */
    public function writeData(User $user, Household $household): bool
    {
        return $user->householdPermissionScopes($household, HouseholdPermission::WriteData) !== [];
    }

    /**
     * Determine whether the user can add, rename and delete the household's Categories.
     *
     * Everyone in the household can see them. Changing them takes the permission to change all of the household's
     * data, which the Owner and the Editor hold.
     */
    public function manageCategories(User $user, Household $household): bool
    {
        return $user->hasHouseholdPermission($household, HouseholdPermission::WriteData, PermissionScope::All);
    }

    /**
     * Determine whether the user can add, rename and delete the household's Payment methods.
     *
     * It has its own ability so that a role can be given one without the other later, without touching any check.
     */
    public function managePaymentMethods(User $user, Household $household): bool
    {
        return $user->hasHouseholdPermission($household, HouseholdPermission::WriteData, PermissionScope::All);
    }
}
