<?php

namespace App\Export;

use App\Models\SubscriptionPrice;

/**
 * Every price each exported Subscription has had: its first price and each Price change after it.
 *
 * It starts from the Subscriptions the requester may read, so a price history is exported only with its Subscription.
 */
final class PriceHistoryPart implements ExportPart
{
    public function name(): string
    {
        return 'price_history';
    }

    public function columns(): array
    {
        return ['id', 'subscription_id', 'effective_from', 'price', 'price_minor', 'currency'];
    }

    public function rows(ExportContext $context): iterable
    {
        $prices = SubscriptionPrice::query()
            ->where('household_id', $context->household->getKey())
            ->whereIn('subscription_id', $context->subscriptions()->reorder()->select('id'))
            ->lazyById(200);

        foreach ($prices as $step) {
            yield [
                'id' => $step->id,
                'subscription_id' => $step->subscription_id,
                'effective_from' => $step->effective_from->format('Y-m-d'),
                'price' => Amount::decimal($step->price_minor, $step->currency),
                'price_minor' => $step->price_minor,
                'currency' => $step->currency,
            ];
        }
    }
}
