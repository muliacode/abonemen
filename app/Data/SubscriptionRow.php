<?php

namespace App\Data;

use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * A Subscription as the list and its page show it: plain words and readable amounts, ready to print.
 *
 * Building one reads the protected fields, so it is only made for the Subscriptions a person may see. Its price is the one
 * valid today, from the price history, so the Subscription's prices must be loaded with it.
 */
readonly class SubscriptionRow
{
    public function __construct(
        public int $id,
        public string $name,
        public string $price,
        public string $cycle,
        public string $nextDateLabel,
        public string $nextDate,
        public string $dateSortKey,
        public bool $dateHasPassed,
        public string $holder,
        public int $holderId,
        public string $category,
        public int $categoryId,
        public ?string $paymentMethod,
        public ?int $paymentMethodId,
        public SubscriptionStatus $status,
        public bool $renewsAutomatically,
        public ?string $notes,
        public ?string $url,
    ) {
        //
    }

    /**
     * Read a Subscription whose Holder, Category and Payment method are loaded.
     */
    public static function of(Subscription $subscription, Household $household, ?string $locale = null): self
    {
        $locale ??= app()->getLocale();
        $today = CarbonImmutable::now($household->timezone)->format('Y-m-d');
        $date = $subscription->next_payment_date;

        return new self(
            id: $subscription->id,
            name: $subscription->name,
            price: $subscription->priceOn(new DateTimeImmutable($today))->format($locale),
            cycle: $subscription->cycle()->label(),
            nextDateLabel: $subscription->renews_automatically ? __('Next payment') : __('Renew by'),
            nextDate: $date->isoFormat('D MMMM YYYY'),
            dateSortKey: $date->format('Y-m-d'),
            dateHasPassed: $date->format('Y-m-d') < $today,
            holder: $subscription->holder->label(),
            holderId: $subscription->holder_id,
            category: $subscription->category->name,
            categoryId: $subscription->category_id,
            paymentMethod: $subscription->paymentMethod?->name,
            paymentMethodId: $subscription->payment_method_id,
            status: $subscription->status,
            renewsAutomatically: $subscription->renews_automatically,
            notes: $subscription->notes,
            url: $subscription->url,
        );
    }
}
