<?php

namespace App\Data;

use Carbon\CarbonImmutable;

/**
 * The dashboard's costs in the Household's main currency, worked out by ConvertedTotals.
 */
readonly class ConvertedFigures
{
    /**
     * @param  CurrencyTotal|null  $total  The one total in the main currency; null when nothing was converted
     * @param  CarbonImmutable|null  $rateDate  The oldest day of the rates it was converted at; null when nothing needed converting
     * @param  list<string>  $unconverted  The currencies that have no rate, so that no single total could be made
     */
    public function __construct(
        public ?CurrencyTotal $total,
        public ?CarbonImmutable $rateDate,
        public array $unconverted,
    ) {
        //
    }
}
