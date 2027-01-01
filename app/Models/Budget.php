<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use App\Enums\BudgetScope;
use App\Enums\HouseholdPermission;
use App\Enums\PermissionScope;
use App\ValueObjects\Money;
use Database\Factories\BudgetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A monthly amount a Household sets for the whole Household, one Category or one Member, in its main currency.
 *
 * The amount is stored protected, so it cannot be summed or compared in SQL. It has no currency of its own: it is in the
 * Household's main currency, as the glossary says, and follows it if an Owner changes it (ADR 0024).
 *
 * Who may see a Budget is decided by BudgetPolicy; scopeVisibleTo is the same rule for a list.
 *
 * @property int $id
 * @property int $household_id
 * @property BudgetScope $scope
 * @property int|null $category_id
 * @property int|null $member_id
 * @property int $amount_minor
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Household $household
 * @property-read Category|null $category
 * @property-read Member|null $member
 */
#[Fillable(['household_id', 'scope', 'category_id', 'member_id', 'amount_minor'])]
class Budget extends Model implements HoldsWaitingProtectedValues
{
    /** @use HasFactory<BudgetFactory> */
    use HasFactory, HasWaitingProtectedValues;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope' => BudgetScope::class,
            'amount_minor' => ProtectedAttribute::class.':household,,int',
        ];
    }

    /**
     * Get the monthly amount, in the Household's main currency.
     */
    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor, $this->household->main_currency);
    }

    /**
     * Say what the Budget is for, in words: the whole Household, a Category by its name, or a Member by who holds the Subscriptions.
     */
    public function subject(): string
    {
        return match ($this->scope) {
            BudgetScope::Household => __('The whole Household'),
            BudgetScope::Category => $this->category->name ?? '',
            BudgetScope::Member => __('Subscriptions held by :member', ['member' => $this->member?->label() ?? '']),
        };
    }

    /**
     * Keep only the Budgets the User may see in the Household.
     *
     * Whoever manages the Household's data (the Owner and the Editor) sees all of them. Anyone else sees only the Budget of
     * the Member their User is signed in as. This is the rule of BudgetPolicy::view, for a list.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, Household $household): void
    {
        $query->where('household_id', $household->getKey());

        if ($user->hasHouseholdPermission($household, HouseholdPermission::WriteData, PermissionScope::All)) {
            return;
        }

        $query->where('scope', BudgetScope::Member)
            ->whereIn('member_id', $user->members()->where('household_id', $household->getKey())->select('id'));
    }

    /**
     * Get the Household this Budget belongs to.
     *
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * Get the Category of a Category Budget.
     *
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Get the Member of a Member Budget.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
