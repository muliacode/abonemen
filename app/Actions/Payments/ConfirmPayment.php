<?php

namespace App\Actions\Payments;

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Models\Payment;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;

/**
 * The one place a Payment moves between Due, Paid and Skipped.
 *
 *     Due     -> Paid (with an amount), Skipped
 *     Paid    -> Paid again with another amount, Due
 *     Skipped -> Due
 *
 * Going back to Due is the way to undo a mistaken tap. Every move is checked again under a lock, so two people confirming
 * the same Payment at once cannot both win. Who may do it is decided by the caller, with the Subscription's permission to
 * change it (SubscriptionPolicy::confirmPayment).
 */
class ConfirmPayment
{
    /**
     * Mark the Payment as Paid. The amount defaults to the scheduled price, the one valid on its day, and is the amount
     * that was really charged when the person types one. A Paid Payment may be given another amount, in its own currency.
     *
     * From then on it never changes by itself: a later Price change does not touch it.
     *
     * @throws PaymentException when it was Skipped in the meantime
     */
    public function paid(Payment $payment, ?Money $amount = null): Payment
    {
        return DB::transaction(function () use ($payment, $amount) {
            $locked = $this->locked($payment);

            if ($locked->status === PaymentStatus::Skipped) {
                throw PaymentException::notDue();
            }

            $locked->load('subscription.prices');

            $expected = $locked->status === PaymentStatus::Paid
                ? Money::ofMinor((int) $locked->amount_minor, (string) $locked->currency)
                : $locked->expected();

            // The currency is the Payment's own: the amount is only ever a different number in it.
            $amount = $amount === null ? $expected : Money::ofMinor($amount->minor, $expected->currency);

            $locked->forceFill([
                'status' => PaymentStatus::Paid,
                'amount_minor' => $amount->minor,
                'currency' => $amount->currency,
                'settled_at' => $locked->settled_at ?? now(),
            ])->save();

            return $locked;
        });
    }

    /**
     * Mark the Payment as Skipped: it was not charged.
     *
     * @throws PaymentException when it was Paid in the meantime
     */
    public function skip(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {
            $locked = $this->locked($payment);

            if ($locked->status === PaymentStatus::Paid) {
                throw PaymentException::notDue();
            }

            $locked->forceFill(['status' => PaymentStatus::Skipped, 'settled_at' => $locked->settled_at ?? now()])->save();

            return $locked;
        });
    }

    /**
     * Put a Paid or Skipped Payment back to Due, so that it can be confirmed again. A Paid one forgets its amount.
     *
     * @throws PaymentException when it is Due already
     */
    public function reopen(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {
            $locked = $this->locked($payment);

            if ($locked->status === PaymentStatus::Due) {
                throw PaymentException::notSettled();
            }

            $locked->forceFill(['status' => PaymentStatus::Due, 'amount_minor' => null, 'currency' => null, 'settled_at' => null])->save();

            return $locked;
        });
    }

    /**
     * Read the Payment again and hold it until the transaction ends, because another change may have moved it meanwhile.
     */
    private function locked(Payment $payment): Payment
    {
        return Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
    }
}
