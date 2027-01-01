<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A published exchange rate: on a day, one unit of the base currency was worth this much of the quote currency.
 *
 * Platform data, not a Household's (ADR 0023): the same rates serve every Household. Only ever added, never changed.
 * Read them through App\Support\ExchangeRates, which turns them into a RateBook.
 *
 * @property int $id
 * @property string $base
 * @property string $quote
 * @property CarbonImmutable $rate_date
 * @property string $rate
 */
#[Fillable(['base', 'quote', 'rate_date', 'rate'])]
class ExchangeRate extends Model
{
    public $timestamps = false;

    /**
     * The currency every stored rate is quoted against: the ECB publishes euro reference rates.
     */
    public const BASE = 'EUR';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate_date' => 'date:Y-m-d',
            'rate' => 'string',
        ];
    }
}
