<?php

namespace App\Enums;

/**
 * The default roles every Household starts with.
 */
enum HouseholdRole: string
{
    case Owner = 'owner';
    case Editor = 'editor';
    case Contributor = 'contributor';
    case Viewer = 'viewer';

    /**
     * Get the display label for the role.
     */
    public function label(): string
    {
        return match ($this) {
            self::Owner => __('Owner'),
            self::Editor => __('Editor'),
            self::Contributor => __('Contributor'),
            self::Viewer => __('Viewer'),
        };
    }

    /**
     * Get one plain sentence on what the role may do, shown wherever a role is chosen.
     */
    public function description(): string
    {
        return match ($this) {
            self::Owner => __('Manages the Household and everything in it.'),
            self::Editor => __('Adds and changes every Subscription, but does not manage the Household.'),
            self::Contributor => __('Adds Subscriptions held by their own Member and changes only those.'),
            self::Viewer => __('Can look at what the Household shows them, but changes nothing.'),
        };
    }

    /**
     * Whether each Household has its own copy of the role, because what it holds can differ from one Household to the next.
     *
     * The Contributor role is: an Owner decides per Household whether Contributors may delete (see ContributorRole).
     * The other default roles are the same everywhere and are shared.
     */
    public function isPerHousehold(): bool
    {
        return $this === self::Contributor;
    }

    /**
     * Whether the role reads every Subscription, Restricted ones included: it holds the permission to see Restricted
     * Subscriptions (data.read at scope "all", ADR 0002). Such a role is never narrowed by Visibility.
     */
    public function seesEveryone(): bool
    {
        return in_array(HouseholdPermission::ReadData->named(PermissionScope::All), $this->permissions(), true);
    }

    /**
     * Get the roles Visibility narrows, which a Restricted Subscription can be shared with whole: the ones that do not see
     * everything, in the order roles are listed everywhere.
     *
     * @return list<self>
     */
    public static function narrowedByVisibility(): array
    {
        return array_values(array_filter(self::cases(), fn (self $role) => ! $role->seesEveryone()));
    }

    /**
     * Get the stored permission names this role carries.
     *
     * For the Contributor role these are the ones every Household gives it; deleting is added per Household.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => array_map(
                fn (HouseholdPermission $permission) => $permission->named($permission->isScoped() ? PermissionScope::All : null),
                HouseholdPermission::cases(),
            ),
            self::Editor => [
                HouseholdPermission::ReadData->named(PermissionScope::All),
                HouseholdPermission::WriteData->named(PermissionScope::All),
                HouseholdPermission::DeleteData->named(PermissionScope::All),
            ],
            self::Contributor => [
                HouseholdPermission::ReadData->named(PermissionScope::Visible),
                HouseholdPermission::WriteData->named(PermissionScope::Own),
            ],
            self::Viewer => [
                HouseholdPermission::ReadData->named(PermissionScope::Visible),
            ],
        };
    }
}
