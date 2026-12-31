<?php

namespace App\Actions\Subscriptions;

use App\Data\SubscriptionDetails;
use App\Enums\SubscriptionStatus;
use App\Exceptions\SubscriptionException;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\SubscriptionPrice;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The one place a Subscription is added or changed, so that its Holder, Category and Payment method are always the
 * Household's own, and its next payment date is never already in the past.
 */
class SaveSubscription
{
    public function __construct(private SyncCurrentPrices $sync)
    {
        //
    }

    /**
     * Add a Subscription. It starts Active, and its price history starts with the price it was given.
     *
     * @throws SubscriptionException when the Holder, Category or Payment method is not the Household's
     */
    public function create(Household $household, SubscriptionDetails $details): Subscription
    {
        return DB::transaction(function () use ($household, $details) {
            $references = $this->checkedReferences($household, $details);

            $nextPaymentDate = $this->upToDate($household, $details, SubscriptionStatus::Active, $details->nextPaymentDate, $details->nextPaymentDate);

            $subscription = Subscription::create([
                'household_id' => $household->getKey(),
                ...$references,
                ...$this->values($details),
                'next_payment_date' => $nextPaymentDate,
                'cycle_start_date' => $details->nextPaymentDate,
                'status' => SubscriptionStatus::Active,
            ]);

            $subscription->prices()->create([
                'household_id' => $household->getKey(),
                'effective_from' => $details->nextPaymentDate,
                'price_minor' => $details->price->minor,
                'currency' => $details->price->currency,
            ]);

            return $subscription;
        });
    }

    /**
     * Change a Subscription, including handing it to another Member.
     *
     * The price typed here corrects the price that is valid today (a typo, say); it is not a Price change, which has its
     * own date and is recorded with RecordPriceChange. Changes that start later stay as they were.
     *
     * @throws SubscriptionException when the Holder, Category or Payment method is not the Household's
     */
    public function update(Subscription $subscription, SubscriptionDetails $details): Subscription
    {
        return DB::transaction(function () use ($subscription, $details) {
            $household = $subscription->household;
            $references = $this->checkedReferences($household, $details);

            // Another change may have deleted it while this one waited for the lock.
            $subscription = Subscription::whereKey($subscription->getKey())->firstOrFail();

            $sameSchedule = $subscription->next_payment_date->toDateString() === $details->nextPaymentDate->format('Y-m-d')
                && $subscription->cycle_count === $details->cycle->count
                && $subscription->cycle_unit === $details->cycle->unit;

            // The cycle counts on from the date that was typed. Saving something else must not move it: a monthly cycle
            // that began on the 31st and sits on the 28th for a short month still returns to the 31st.
            $start = $sameSchedule ? $subscription->cycle_start_date : $details->nextPaymentDate;

            $subscription->update([
                ...$references,
                ...Arr::except($this->values($details), ['price_minor', 'currency']),
                'next_payment_date' => $this->upToDate($household, $details, $subscription->status, $start, $sameSchedule ? $subscription->next_payment_date : $details->nextPaymentDate),
                'cycle_start_date' => $start,
            ]);

            $this->correctPrice($subscription, $details);

            return $subscription;
        });
    }

    /**
     * Make the price history say the typed price is the one valid today, then copy it onto the Subscription.
     */
    private function correctPrice(Subscription $subscription, SubscriptionDetails $details): void
    {
        $today = CarbonImmutable::now($subscription->household->timezone)->format('Y-m-d');

        $subscription->load('prices');

        $valid = $subscription->priceHistory()->pointOn(new DateTimeImmutable($today));

        if (! $valid->price->equals($details->price)) {
            $step = $valid->id === null ? null : SubscriptionPrice::find($valid->id);

            ($step ?? new SubscriptionPrice([
                'household_id' => $subscription->household_id,
                'subscription_id' => $subscription->getKey(),
                'effective_from' => $subscription->cycle_start_date,
            ]))->fill(['price_minor' => $details->price->minor, 'currency' => $details->price->currency])->save();
        }

        $this->sync->forSubscription($subscription, $today);
    }

    /**
     * The plain values of the details.
     *
     * @return array<string, mixed>
     */
    private function values(SubscriptionDetails $details): array
    {
        return [
            'name' => $details->name,
            'notes' => $details->notes,
            'url' => $details->url,
            'price_minor' => $details->price->minor,
            'currency' => $details->price->currency,
            'cycle_count' => $details->cycle->count,
            'cycle_unit' => $details->cycle->unit,
            'renews_automatically' => $details->renewsAutomatically,
            ...$this->commitmentValues($details),
        ];
    }

    /**
     * The Commitment's columns: the end date and the renewal length plain, the fee protected (ADR 0005, 0014). A fee of none is
     * stored as nothing.
     *
     * @return array<string, mixed>
     */
    private function commitmentValues(SubscriptionDetails $details): array
    {
        $commitment = $details->commitment;

        return [
            'commitment_ends_on' => $commitment?->endsOn,
            'commitment_renewal_months' => $commitment?->renewalMonths,
            'commitment_fee' => $commitment === null || $commitment->fee->kind() === 'none' ? null : $commitment->fee->toArray(),
        ];
    }

    /**
     * Make sure the Holder, the Category and the Payment method are the Household's, and settle on the Category.
     *
     * The Household's lists and Members are locked first, so that a Category being deleted or a Member being removed at
     * the same moment cannot be left holding this Subscription.
     *
     * @return array{holder_id: int, category_id: int, payment_method_id: int|null}
     *
     * @throws SubscriptionException
     */
    private function checkedReferences(Household $household, SubscriptionDetails $details): array
    {
        $household->lockLists();
        $household->lockMembers();

        if (! $household->members()->whereKey($details->holderId)->exists()) {
            throw SubscriptionException::holderGone();
        }

        if ($details->categoryId === null) {
            $categoryId = $household->fallbackCategory()->getKey();
        } elseif ($household->categories()->whereKey($details->categoryId)->exists()) {
            $categoryId = $details->categoryId;
        } else {
            throw SubscriptionException::categoryGone();
        }

        if ($details->paymentMethodId !== null && ! $household->paymentMethods()->whereKey($details->paymentMethodId)->exists()) {
            throw SubscriptionException::paymentMethodGone();
        }

        return [
            'holder_id' => $details->holderId,
            'category_id' => $categoryId,
            'payment_method_id' => $details->paymentMethodId,
        ];
    }

    /**
     * Get the date to store as the next payment date: the given one, moved forward by the cycle (counted from its
     * start) if it has already passed in the Household's time zone.
     *
     * A date typed in the past, such as the day a plan began, would otherwise wait for the next run of the advance
     * command. A Subscription that does not renew automatically keeps its date: it is the day it must be renewed by.
     */
    private function upToDate(Household $household, SubscriptionDetails $details, SubscriptionStatus $status, DateTimeImmutable $start, DateTimeImmutable $date): DateTimeImmutable
    {
        $today = CarbonImmutable::now($household->timezone)->format('Y-m-d');

        if (! $details->renewsAutomatically || ! $status->advancesNextPaymentDate() || $date->format('Y-m-d') >= $today) {
            return $date;
        }

        return $details->cycle->firstOnOrAfter($start, new DateTimeImmutable($today));
    }
}
