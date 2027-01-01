<?php

namespace Tests\Concerns;

use App\Enums\BudgetScope;
use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Household;
use App\Models\Member;
use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Budgets, and the people who may or may not see them, for tests. Use it together with BuildsSubscriptions.
 */
trait BuildsBudgets
{
    /**
     * A Budget for the whole Household, or for a Category or a Member, in minor units of the main currency.
     */
    private function budget(int $minor, Category|Member|null $for = null, ?Household $household = null): Budget
    {
        $household ??= $this->household;

        return Budget::factory()->create([
            'household_id' => $household->id,
            'scope' => match (true) {
                $for instanceof Category => BudgetScope::Category,
                $for instanceof Member => BudgetScope::Member,
                default => BudgetScope::Household,
            },
            'category_id' => $for instanceof Category ? $for->id : null,
            'member_id' => $for instanceof Member ? $for->id : null,
            'amount_minor' => $minor,
        ]);
    }

    private function category(string $name, ?Household $household = null): Category
    {
        return Category::factory()->create(['household_id' => ($household ?? $this->household)->id, 'name' => $name]);
    }

    /**
     * A User with the role a Contributor will have: reads what is visible and changes only what its own Member holds.
     */
    private function contributor(?Household $household = null): User
    {
        $household ??= $this->household;

        $user = User::factory()->create();
        $household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'own-only', 'guard_name' => 'web', 'household_id' => $household->id]);
        $role->givePermissionTo(
            Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Visible), 'web'),
            Permission::findOrCreate(HouseholdPermission::WriteData->named(PermissionScope::Own), 'web'),
        );
        $user->assignHouseholdRole($household, 'own-only');
        $user->switchHousehold($household);

        return $user->fresh();
    }

    /**
     * Someone of a role, by name, for a table of who may do what. The Contributor is the role described above.
     */
    private function person(string $who): User
    {
        return match ($who) {
            'owner' => $this->owner,
            'editor' => $this->userWith(HouseholdRole::Editor),
            'contributor' => $this->contributor(),
            'viewer' => $this->userWith(HouseholdRole::Viewer),
            'instance admin' => User::factory()->instanceAdmin()->create(),
            'outsider' => User::factory()->create(),
            default => throw new \InvalidArgumentException($who),
        };
    }
}
