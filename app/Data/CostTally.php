<?php

namespace App\Data;

use App\ValueObjects\Money;

/**
 * What a group of charges cost, added up per currency and, when exchange rates are on, in the Household's main currency.
 *
 * Each charge is added in its own currency and, if it could be converted at the rate of its day, into the main currency as
 * well; a currency that some charge could not be converted for is remembered in `missing`, so that a converted figure is never
 * shorter than it says. It is filled by Statistics and only read afterwards.
 */
final class CostTally
{
    /** @var array<string, int> Minor units by currency */
    public array $byCurrency = [];

    /** @var int Minor units of the main currency, of the charges that could be converted */
    public int $converted = 0;

    /** @var array<string, true> The currencies with at least one charge that could not be converted */
    public array $missing = [];

    public function add(Money $amount): void
    {
        $this->byCurrency[$amount->currency] = ($this->byCurrency[$amount->currency] ?? 0) + $amount->minor;
    }

    public function addConverted(Money $amount): void
    {
        $this->converted += $amount->minor;
    }

    public function addUnconverted(string $currency): void
    {
        $this->missing[$currency] = true;
    }

    /**
     * Add another tally to this one.
     */
    public function merge(self $other): void
    {
        foreach ($other->byCurrency as $currency => $minor) {
            $this->byCurrency[$currency] = ($this->byCurrency[$currency] ?? 0) + $minor;
        }

        $this->converted += $other->converted;
        $this->missing += $other->missing;
    }

    /**
     * Get the cost in a view: a currency on its own, or everything in the main currency.
     */
    public function in(string $view, string $main): Money
    {
        return $view === StatisticsFigures::CONVERTED
            ? Money::ofMinor($this->converted, $main)
            : Money::ofMinor($this->byCurrency[$view] ?? 0, $view);
    }

    /**
     * Get the currencies a converted figure is short of, sorted.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = array_keys($this->missing);
        sort($missing);

        return $missing;
    }
}
