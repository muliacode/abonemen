<?php

namespace App\Data;

use App\Models\Budget;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * How much of one Budget is used this month, in the Household's main currency.
 */
readonly class BudgetFigures
{
    /**
     * @param  Money  $amount  The Budget's monthly amount
     * @param  Money  $use  The monthly equivalent of the Subscriptions in scope that could be counted
     * @param  int  $percent  The use as a whole percentage of the amount, rounded down, so that it never says 100% of a Budget that is not used up
     * @param  list<string>  $uncounted  The currencies left out because there is no exchange rate for them (every other currency while rates are off)
     * @param  CarbonImmutable|null  $rateDate  The oldest day of the rates used, when anything was converted
     */
    public function __construct(
        public Budget $budget,
        public Money $amount,
        public Money $use,
        public int $percent,
        public array $uncounted,
        public ?CarbonImmutable $rateDate,
    ) {
        //
    }

    /**
     * Whether more is used than the Budget allows. Using exactly the amount is not over.
     */
    public function isOver(): bool
    {
        return $this->use->minor > $this->amount->minor;
    }

    /**
     * How much more is used than the Budget allows, or null while it is not over.
     */
    public function overBy(): ?Money
    {
        return $this->isOver() ? Money::ofMinor($this->use->minor - $this->amount->minor, $this->amount->currency) : null;
    }

    /**
     * How much is left, or null once the Budget is used up or over.
     */
    public function left(): ?Money
    {
        return $this->use->minor < $this->amount->minor ? Money::ofMinor($this->amount->minor - $this->use->minor, $this->amount->currency) : null;
    }
}
