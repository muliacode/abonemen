<?php

namespace App\Actions\Households;

use App\Enums\BudgetScope;
use App\Exceptions\BudgetException;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Household;
use App\Models\Member;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;

/**
 * The one place a Budget is set or changed, so that a Household has at most one for the whole Household, one for each Category
 * and one for each Member.
 *
 * The amounts are protected, so the database cannot enforce that: the Household row is locked and the Budgets are compared
 * in memory.
 */
class SaveBudget
{
    /**
     * Set a Budget for the whole Household, a Category or a Member.
     *
     * @param  int|null  $targetId  The Category's or the Member's id; none for the whole Household
     *
     * @throws BudgetException when there is one already for it, or the Category or Member is not in the Household
     */
    public function create(Household $household, BudgetScope $scope, ?int $targetId, Money $amount): Budget
    {
        return DB::transaction(function () use ($household, $scope, $targetId, $amount) {
            $household->lockLists();

            $targetId = $this->target($household, $scope, $targetId);

            $column = match ($scope) {
                BudgetScope::Household => null,
                BudgetScope::Category => 'category_id',
                BudgetScope::Member => 'member_id',
            };

            $taken = Budget::query()
                ->where('household_id', $household->getKey())
                ->where('scope', $scope)
                ->when($column, fn ($query) => $query->where($column, $targetId))
                ->exists();

            if ($taken) {
                throw BudgetException::taken();
            }

            return Budget::create([
                'household_id' => $household->getKey(),
                'scope' => $scope,
                'category_id' => $scope === BudgetScope::Category ? $targetId : null,
                'member_id' => $scope === BudgetScope::Member ? $targetId : null,
                'amount_minor' => $amount->minor,
            ]);
        });
    }

    /**
     * Change a Budget's amount.
     */
    public function change(Budget $budget, Money $amount): Budget
    {
        return DB::transaction(function () use ($budget, $amount) {
            $budget->household->lockLists();

            // Another change may have deleted it while this one waited for the lock.
            $budget = Budget::whereKey($budget->getKey())->firstOrFail();

            $budget->update(['amount_minor' => $amount->minor]);

            return $budget;
        });
    }

    /**
     * Check that the Category or Member is one of the Household's, and give its id (none for the whole Household).
     *
     * @throws BudgetException when it is not
     */
    private function target(Household $household, BudgetScope $scope, ?int $targetId): ?int
    {
        if ($scope === BudgetScope::Household) {
            return null;
        }

        $model = $scope === BudgetScope::Category ? Category::class : Member::class;

        if ($targetId === null || ! $model::query()->where('household_id', $household->getKey())->whereKey($targetId)->exists()) {
            throw BudgetException::unknownTarget();
        }

        return $targetId;
    }
}
