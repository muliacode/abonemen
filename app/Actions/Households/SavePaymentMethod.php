<?php

namespace App\Actions\Households;

use App\Models\PaymentMethod;

class SavePaymentMethod extends SaveListItem
{
    protected function model(): string
    {
        return PaymentMethod::class;
    }
}
