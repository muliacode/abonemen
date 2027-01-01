<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use App\Enums\PaymentStatus;
use App\ValueObjects\Money;
use App\ValueObjects\Rate;
use Carbon\CarbonImmutable;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A single charge of a Subscription in a Household that records its payments (ADR 0004). It is Due until someone
 * confirms it as Paid, with the amount that was really charged, or Skipped.
 *
 * Only a Paid Payment holds an amount, stored protected with the Household's key (ADR 0005), so it can never be summed in
 * SQL: add up in memory. A Due Payment is worth what the price history says on its day (expected()), and a Paid one is
 * fixed: nothing that changes a price ever touches it.
 *
 * The one place that moves a Payment between statuses is App\Actions\Payments\ConfirmPayment, and the one place that makes
 * Due ones is App\Actions\Payments\GenerateDuePayments.
 *
 * @property int $id
 * @property int $household_id
 * @property int $subscription_id
 * @property CarbonImmutable $due_on
 * @property PaymentStatus $status
 * @property int|null $amount_minor
 * @property string|null $currency
 * @property string|null $rate
 * @property string|null $rate_currency
 * @property CarbonImmutable|null $rate_date
 * @property Carbon|null $settled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Subscription $subscription
 */
#[Fillable(['household_id', 'subscription_id', 'due_on', 'status', 'amount_minor', 'currency', 'rate', 'rate_currency', 'rate_date', 'settled_at'])]
class Payment extends Model implements HoldsWaitingProtectedValues
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory, HasWaitingProtectedValues;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'status' => PaymentStatus::class,
            'amount_minor' => ProtectedAttribute::class.':household,,int',
            'rate' => 'string',
            'rate_date' => 'date:Y-m-d',
            'settled_at' => 'datetime',
        ];
    }

    /**
     * Get what it is worth: the amount that was paid once it is Paid, otherwise the price valid on its day.
     *
     * Load the Subscription's prices with it. A Skipped Payment is worth nothing and has no amount.
     */
    public function amount(): ?Money
    {
        return match ($this->status) {
            PaymentStatus::Paid => Money::ofMinor((int) $this->amount_minor, (string) $this->currency),
            PaymentStatus::Due => $this->expected(),
            PaymentStatus::Skipped => null,
        };
    }

    /**
     * Get the rate this Payment was converted at when it was confirmed, or null when it was not converted then: exchange rates
     * were off, or there was no rate. It is the Payment's own, frozen (ADR 0023), so statistics and Budgets use it instead
     * of today's rate and a past period never changes.
     */
    public function frozenRate(): ?Rate
    {
        if ($this->status !== PaymentStatus::Paid || $this->rate === null || $this->rate_currency === null) {
            return null;
        }

        return new Rate((string) $this->currency, $this->rate_currency, $this->rate, $this->rate_date);
    }

    /**
     * Get what a Paid Payment was worth in the Household's main currency when it was confirmed, or null when it was not
     * converted then.
     */
    public function convertedAmount(): ?Money
    {
        $rate = $this->frozenRate();
        $amount = $this->amount();

        return $rate === null || $amount === null ? null : $rate->apply($amount);
    }

    /**
     * Get the scheduled price: what the Subscription costs on the Payment's day, in the currency valid then. It is the
     * amount a Payment is confirmed with unless the person types another.
     */
    public function expected(): Money
    {
        return $this->subscription->priceOn($this->due_on);
    }

    /**
     * Whether it is still Due on a day that is after its own: it should have been confirmed by now.
     */
    public function isOverdueOn(CarbonImmutable $today): bool
    {
        return $this->status === PaymentStatus::Due && $this->due_on->format('Y-m-d') < $today->format('Y-m-d');
    }

    /**
     * Keep only the Payments that are still Due.
     *
     * @param  Builder<static>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->where('status', PaymentStatus::Due);
    }

    /**
     * Keep only the Due Payments whose day is before the given day: the ones that should have been confirmed by then.
     *
     * A Payment due today is Due, not overdue. The day is a plain date in the Household's own time zone (Household::today).
     * Overdue-payment Reminders and "needs action" ask this.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOverdueOn(Builder $query, CarbonImmutable $today): void
    {
        $query->where('status', PaymentStatus::Due)->whereDate('due_on', '<', $today->format('Y-m-d'));
    }

    /**
     * Keep only the Payments of the Subscriptions the User may read in the Household (see Subscription::scopeReadableBy).
     *
     * @param  Builder<static>  $query
     */
    public function scopeReadableBy(Builder $query, User $user, Household $household): void
    {
        $query->whereIn('subscription_id', Subscription::query()->readableBy($user, $household)->where('household_id', $household->getKey())->select('id'));
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
