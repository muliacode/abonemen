<?php

namespace App\Actions\Households;

use App\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;

class DeletePaymentMethod
{
    /**
     * Delete a Payment method. A Subscription paid with it is left with no Payment method, which is a valid state.
     *
     * The ticket that adds Subscriptions makes payment_method_id nullable and set to null on delete, and tests it.
     */
    public function handle(PaymentMethod $paymentMethod): void
    {
        DB::transaction(function () use ($paymentMethod) {
            $paymentMethod->household->lockLists();

            PaymentMethod::whereKey($paymentMethod->getKey())->delete();
        });
    }
}
