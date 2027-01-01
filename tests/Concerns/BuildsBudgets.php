<?php

namespace Tests\Concerns;

use App\Enums\BudgetScope;
use App\Enums\HouseholdRole;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Household;
use App\Models\Member;
use App\Models\User;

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
     * Someone of a role, by name, for a table of who may do what. The Contributor reads what is visible and changes only what its own Member holds.
     */
    private function person(string $who): User
    {
        return match ($who) {
            'owner' => $this->owner,
            'editor' => $this->userWith(HouseholdRole::Editor),
            'contributor' => $this->userWith(HouseholdRole::Contributor),
            'viewer' => $this->userWith(HouseholdRole::Viewer),
            'instance admin' => User::factory()->instanceAdmin()->create(),
            'outsider' => User::factory()->create(),
            default => throw new \InvalidArgumentException($who),
        };
    }
}
