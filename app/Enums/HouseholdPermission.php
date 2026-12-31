<?php

namespace App\Enums;

/**
 * An ability within a Household. Scoped abilities are stored as "ability:scope",
 * for example "data.write:own".
 */
enum HouseholdPermission: string
{
    case ManageHousehold = 'household.manage';
    case ReadData = 'data.read';
    case WriteData = 'data.write';

    /**
     * Deleting a Subscription for good. It is separate from changing one so that a role can be allowed to change its own
     * Subscriptions without being allowed to rewrite history: the Contributor role holds it only when an Owner switches it on.
     */
    case DeleteData = 'data.delete';

    /**
     * Determine if the ability comes in scopes (all, own, visible).
     */
    public function isScoped(): bool
    {
        return match ($this) {
            self::ManageHousehold => false,
            self::ReadData, self::WriteData, self::DeleteData => true,
        };
    }

    /**
     * Get the stored permission name, with its scope if it has one.
     */
    public function named(?PermissionScope $scope = null): string
    {
        return $scope ? "{$this->value}:{$scope->value}" : $this->value;
    }
}
