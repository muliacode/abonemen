<?php

namespace App\Data;

use App\Enums\StatisticsBasis;
use App\Enums\StatisticsDimension;
use App\Enums\StatisticsWindow;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * What the statistics say: the cost of each of 24 months (the last 12 with the current one, and the next 12), and the cost of
 * each window split by Category, Member and Payment method.
 *
 * Every figure is held per currency and, when exchange rates are on, converted into the main currency as well. A view says which
 * of those is read: a currency code, or CONVERTED. Nothing here decides what counts as a cost: Statistics does.
 */
final readonly class StatisticsFigures
{
    /** The view that adds every currency up in the main currency. */
    public const CONVERTED = 'converted';

    /** How many rows a breakdown shows before the rest are folded into one. */
    public const MAX_GROUPS = 12;

    /**
     * @param  list<StatisticsMonth>  $months  Oldest first, 24 of them
     * @param  array<string, array<string, list<CostGroup>>>  $groups  By dimension and window, every group, in no order
     * @param  list<string>  $currencies  Every currency something is charged in, sorted
     * @param  bool  $ratesAreOn  Whether exchange rates were on when the figures were made
     * @param  CarbonImmutable|null  $rateFrom  The oldest day of the rates a conversion used
     * @param  CarbonImmutable|null  $rateTo  The newest day of the rates a conversion used
     * @param  CarbonImmutable|null  $recordedSince  The day the Household's stored Payments take over from calculated ones, in Recorded mode
     */
    public function __construct(
        public array $months,
        public array $groups,
        public array $currencies,
        public string $mainCurrency,
        public bool $ratesAreOn,
        public ?CarbonImmutable $rateFrom,
        public ?CarbonImmutable $rateTo,
        public ?CarbonImmutable $recordedSince,
    ) {
        //
    }

    /**
     * Whether a converted view makes sense: rates are on and something is charged in a currency other than the main one.
     */
    public function canConvert(): bool
    {
        return $this->ratesAreOn && array_diff($this->currencies, [$this->mainCurrency]) !== [];
    }

    /**
     * Get the views that can be chosen: each currency, then the converted one.
     *
     * @return list<string>
     */
    public function views(): array
    {
        return [...$this->currencies, ...($this->canConvert() ? [self::CONVERTED] : [])];
    }

    /**
     * Get the view shown when none was chosen: the main currency when something is charged in it, else the first currency.
     */
    public function defaultView(): ?string
    {
        return in_array($this->mainCurrency, $this->currencies, true) ? $this->mainCurrency : ($this->currencies[0] ?? null);
    }

    /**
     * Get the months of a window, or all of them.
     *
     * @return list<StatisticsMonth>
     */
    public function months(?StatisticsWindow $window = null): array
    {
        return match ($window) {
            null => $this->months,
            StatisticsWindow::Past => array_slice($this->months, 0, StatisticsWindow::MONTHS),
            StatisticsWindow::Next => array_slice($this->months, StatisticsWindow::MONTHS, StatisticsWindow::MONTHS),
        };
    }

    /**
     * Get what a window is made of: calculated, recorded, or both.
     */
    public function basis(StatisticsWindow $window): StatisticsBasis
    {
        return StatisticsBasis::combine(array_map(fn (StatisticsMonth $month) => $month->basis, $this->months($window)));
    }

    /**
     * Get what a window costs altogether, or all 24 months.
     */
    public function total(?StatisticsWindow $window = null): CostTally
    {
        $total = new CostTally;

        foreach ($this->months($window) as $month) {
            $total->merge($month->cost);
        }

        return $total;
    }

    /**
     * Get the rows of a breakdown in a view, biggest first, without the ones that cost nothing in it, and the rest folded into
     * one row when there are more than MAX_GROUPS.
     *
     * @return list<CostGroup>
     */
    public function breakdown(StatisticsDimension $dimension, StatisticsWindow $window, string $view): array
    {
        $groups = array_values(array_filter(
            $this->groups[$dimension->value][$window->value] ?? [],
            fn (CostGroup $group) => $this->amount($group->cost, $view)->minor > 0,
        ));

        usort($groups, fn (CostGroup $a, CostGroup $b) => [$this->amount($b->cost, $view)->minor, mb_strtolower($a->label)] <=> [$this->amount($a->cost, $view)->minor, mb_strtolower($b->label)]);

        if (count($groups) <= self::MAX_GROUPS) {
            return $groups;
        }

        $rest = new CostTally;

        foreach (array_slice($groups, self::MAX_GROUPS - 1) as $group) {
            $rest->merge($group->cost);
        }

        return [
            ...array_slice($groups, 0, self::MAX_GROUPS - 1),
            new CostGroup(__('Others (:count)', ['count' => count($groups) - (self::MAX_GROUPS - 1)]), $rest, isRest: true),
        ];
    }

    /**
     * Get the cost in a view.
     */
    public function amount(CostTally $cost, string $view): Money
    {
        return $cost->in($view, $this->mainCurrency);
    }

    /**
     * Whether anything is charged in the view in the 24 months.
     */
    public function hasCost(string $view): bool
    {
        foreach ($this->months as $month) {
            if ($this->amount($month->cost, $view)->minor > 0) {
                return true;
            }
        }

        return false;
    }
}
