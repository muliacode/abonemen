<?php

namespace App\Enums;

/**
 * What the cost is split by: the Category of a Subscription, the Member who holds it, or the Payment method that pays it.
 */
enum StatisticsDimension: string
{
    case Category = 'category';
    case Member = 'member';
    case PaymentMethod = 'payment-method';

    public function heading(): string
    {
        return match ($this) {
            self::Category => __('Cost by category'),
            self::Member => __('Cost by member'),
            self::PaymentMethod => __('Cost by payment method'),
        };
    }

    /**
     * The name of the first column of the table: what each row is.
     */
    public function column(): string
    {
        return match ($this) {
            self::Category => __('Category'),
            self::Member => __('Member'),
            self::PaymentMethod => __('Payment method'),
        };
    }
}
