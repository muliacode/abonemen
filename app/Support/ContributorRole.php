<?php

namespace App\Support;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Household;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Contributor role of a Household (ADR 0020).
 *
 * Unlike the other default roles it is not shared: every Household has its own, because one of its permissions, deleting
 * the Subscriptions a Contributor holds, is the Owner's choice per Household. That choice is nothing but the role holding
 * or not holding the permission, so every check goes through the same permissions as any other role.
 */
class ContributorRole
{
    /**
     * Get the Household's Contributor role, making it with the permissions every Household gives it when it has none yet.
     *
     * A role that exists keeps what it holds, including the delete permission an Owner switched on: only what is missing
     * from the defaults is added.
     */
    public function for(Household $household): Role
    {
        $role = $this->find($household) ?? Role::query()->create([
            'name' => HouseholdRole::Contributor->value,
            'guard_name' => 'web',
            $this->teamKey() => $household->getKey(),
        ]);

        $role->givePermissionTo(array_map(
            fn (string $name) => Permission::findOrCreate($name, 'web'),
            HouseholdRole::Contributor->permissions(),
        ));

        return $role;
    }

    /**
     * Whether the Household's Contributors may delete the Subscriptions they hold. Off until an Owner switches it on.
     */
    public function mayDelete(Household $household): bool
    {
        return $this->find($household)?->permissions->contains('name', self::deletePermission()) ?? false;
    }

    /**
     * Let the Household's Contributors delete the Subscriptions they hold, or take that away again.
     */
    public function allowDelete(Household $household, bool $allowed): void
    {
        // Taking it away from a Household that never had a Contributor role has nothing to take away.
        $role = $allowed ? $this->for($household) : $this->find($household);

        if ($allowed) {
            $role->givePermissionTo(Permission::findOrCreate(self::deletePermission(), 'web'));
        } elseif ($role?->permissions->contains('name', self::deletePermission())) {
            $role->revokePermissionTo(self::deletePermission());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The stored name of the permission to delete the Subscriptions one holds.
     */
    private static function deletePermission(): string
    {
        return HouseholdPermission::DeleteData->named(PermissionScope::Own);
    }

    private function find(Household $household): ?Role
    {
        return Role::query()
            ->where('name', HouseholdRole::Contributor->value)
            ->where('guard_name', 'web')
            ->where($this->teamKey(), $household->getKey())
            ->first();
    }

    private function teamKey(): string
    {
        return config('permission.column_names.team_foreign_key');
    }
}
