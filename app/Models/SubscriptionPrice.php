<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use App\ValueObjects\Money;
use App\ValueObjects\PricePoint;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step of a Subscription's price history: a price that applies from a date on. The first row is the price the
 * Subscription started with; every other one is a Price change.
 *
 * Read the history through Subscription::priceHistory() and ask it for the price on a date; do not pick rows by hand.
 *
 * The price is stored protected, so it cannot be sorted or summed in SQL. The date and the currency are plain.
 *
 * @property int $id
 * @property int $household_id
 * @property int $subscription_id
 * @property CarbonImmutable $effective_from
 * @property int $price_minor
 * @property string $currency
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Subscription $subscription
 */
#[Fillable(['household_id', 'subscription_id', 'effective_from', 'price_minor', 'currency'])]
class SubscriptionPrice extends Model implements HoldsWaitingProtectedValues
{
    use HasWaitingProtectedValues;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'price_minor' => ProtectedAttribute::class.':household,,int',
        ];
    }

    /**
     * Get the price of this step, in its currency.
     */
    public function price(): Money
    {
        return Money::ofMinor($this->price_minor, $this->currency);
    }

    /**
     * Get this step as the price history works with it.
     */
    public function point(): PricePoint
    {
        return new PricePoint($this->effective_from, $this->price(), $this->id);
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
