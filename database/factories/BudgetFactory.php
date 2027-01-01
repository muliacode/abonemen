<?php

namespace Database\Factories;

use App\Enums\BudgetScope;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Household;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Budget>
 */
class BudgetFactory extends Factory
{
    /**
     * Define the model's default state: a Budget for the whole Household.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'scope' => BudgetScope::Household,
            'category_id' => null,
            'member_id' => null,
            'amount_minor' => fake()->numberBetween(5_000, 50_000),
        ];
    }

    /**
     * A Budget for one Category of the Household.
     */
    public function forCategory(Category $category): static
    {
        return $this->state(fn () => ['household_id' => $category->household_id, 'scope' => BudgetScope::Category, 'category_id' => $category->id]);
    }

    /**
     * A Budget for one Member of the Household.
     */
    public function forMember(Member $member): static
    {
        return $this->state(fn () => ['household_id' => $member->household_id, 'scope' => BudgetScope::Member, 'member_id' => $member->id]);
    }
}
