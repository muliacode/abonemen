<?php

namespace App\Export;

use App\Models\Payment;

/**
 * The stored Payments of each exported Subscription: Recorded mode's Due, Paid and Skipped charges, kept when a Household
 * goes back to Projected. A Household that never recorded has none.
 *
 * It starts from the Subscriptions the requester may read, so a Payment is exported only with its Subscription. Only a Paid
 * Payment has an amount, and it is exactly what was paid: it never follows a later Price change. It also keeps the exchange
 * rate it was converted at, when exchange rates were on (ADR 0023).
 */
final class PaymentsPart implements ExportPart
{
    public function name(): string
    {
        return 'payments';
    }

    public function columns(): array
    {
        return ['id', 'subscription_id', 'due_on', 'status', 'amount', 'amount_minor', 'currency', 'settled_at', 'rate', 'rate_currency', 'rate_date'];
    }

    public function rows(ExportContext $context): iterable
    {
        $payments = Payment::query()
            ->where('household_id', $context->household->getKey())
            ->whereIn('subscription_id', $context->subscriptions()->reorder()->select('id'))
            ->lazyById(200);

        foreach ($payments as $payment) {
            yield [
                'id' => $payment->id,
                'subscription_id' => $payment->subscription_id,
                'due_on' => $payment->due_on->format('Y-m-d'),
                'status' => $payment->status->value,
                'amount' => $payment->amount_minor === null ? null : Amount::decimal($payment->amount_minor, $payment->currency),
                'amount_minor' => $payment->amount_minor,
                'currency' => $payment->currency,
                'settled_at' => $payment->settled_at?->utc()->format('Y-m-d\TH:i:s\Z'),
                'rate' => $payment->rate,
                'rate_currency' => $payment->rate_currency,
                'rate_date' => $payment->rate_date?->format('Y-m-d'),
            ];
        }
    }
}
