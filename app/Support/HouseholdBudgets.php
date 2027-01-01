<?php

namespace App\Support;

use App\Data\BudgetFigures;
use App\Enums\BudgetScope;
use App\Models\Budget;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The Budgets a User may see in a Household, each with its use: the page and the dashboard line both read them here.
 *
 * What a User may see is Budget::scopeVisibleTo (the rule of BudgetPolicy). The use of a Budget counts every Subscription in
 * its scope, not only those the User may read: a Budget is shown to Owners and Editors, who read everything (ADR 0002), and
 * to a Member's own User, for whom it holds only the Subscriptions they hold and so can always see.
 */
class HouseholdBudgets
{
    public function __construct(private BudgetUse $use, private ExchangeRates $rates)
    {
        //
    }

    /**
     * @return list<BudgetFigures> The whole Household first, then Categories and Members by their name
     */
    public function for(User $user, Household $household, CarbonImmutable $today): array
    {
        $budgets = Budget::query()
            ->visibleTo($user, $household)
            ->with(['category', 'member'])
            ->get()
            ->each(fn (Budget $budget) => $budget->setRelation('household', $household));

        if ($budgets->isEmpty()) {
            return [];
        }

        // Through the same read scope as everything else (ADR 0029). For anyone who sees a Budget it is every Subscription, or only
        // what they hold; a role that reads less would get a use made only of what it may see.
        $subscriptions = Subscription::query()->readableBy($user, $household)->with('prices')->get();

        $main = $household->main_currency;
        $currencies = $subscriptions->toBase()->map(fn (Subscription $subscription) => $subscription->priceOn($today)->currency)->push($main)->unique()->values();
        $book = $this->rates->bookFor($currencies, $today);

        $figures = $this->use->of($budgets, $subscriptions->all(), $main, $book, $today);

        // The whole Household, then Categories, then Members: the order the scopes are declared in.
        $order = fn (Budget $budget) => [array_search($budget->scope, BudgetScope::cases(), true), mb_strtolower(self::name($budget))];

        usort($figures, fn (BudgetFigures $a, BudgetFigures $b) => $order($a->budget) <=> $order($b->budget));

        return $figures;
    }

    /**
     * What a Budget is for, as a name: the Category's name or the Member's label. Empty for the whole Household.
     */
    public static function name(Budget $budget): string
    {
        return $budget->category->name ?? $budget->member?->label() ?? '';
    }
}
