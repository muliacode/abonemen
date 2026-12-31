<?php

namespace App\Actions\Households;

use App\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;

class DeletePaymentMethod
{
    /**
     * Delete a Payment method. A Subscription paid with it is left with no Payment method, which is a valid state.
     *
     * payment_method_id on a Subscription is nullable and set to null on delete (ADR 0009), so nothing needs moving.
     */
    public function handle(PaymentMethod $paymentMethod): void
    {
        DB::transaction(function () use ($paymentMethod) {
            $paymentMethod->household->lockLists();

            PaymentMethod::whereKey($paymentMethod->getKey())->delete();
        });
    }
}
