<?php

namespace App\Export;

/**
 * The Commitment (minimum term) of each exported Subscription that has one, with the early-cancellation fee it was given.
 *
 * The fee is exported as it is stored: its kind and the one value that kind needs. It is what cancelling early is expected
 * to cost, never a payment, and it is not in any amount of the `subscriptions` list.
 *
 * It starts from the Subscriptions the requester may read, so a Commitment is exported only with its Subscription.
 */
final class CommitmentsPart implements ExportPart
{
    public function name(): string
    {
        return 'commitments';
    }

    public function columns(): array
    {
        return ['subscription_id', 'ends_on', 'renewal_months', 'fee_kind', 'fee_amount', 'fee_amount_minor', 'fee_currency', 'fee_percent'];
    }

    public function rows(ExportContext $context): iterable
    {
        foreach ($context->subscriptions()->whereNotNull('commitment_ends_on')->lazyById(200) as $subscription) {
            $commitment = $subscription->commitment();
            $fixed = $commitment->fee->fixedAmount();

            yield [
                'subscription_id' => $subscription->id,
                'ends_on' => $commitment->endsOn->format('Y-m-d'),
                'renewal_months' => $commitment->renewalMonths,
                'fee_kind' => $commitment->fee->kind(),
                'fee_amount' => $fixed === null ? null : Amount::decimal($fixed->minor, $fixed->currency),
                'fee_amount_minor' => $fixed?->minor,
                'fee_currency' => $fixed?->currency,
                'fee_percent' => $commitment->fee->percent(),
            ];
        }
    }
}
