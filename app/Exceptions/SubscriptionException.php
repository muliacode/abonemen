<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a Subscription is saved with a Holder, Category or Payment method that is not (or is no longer) the Household's.
 */
final class SubscriptionException extends RuntimeException
{
    public const HOLDER = 'holder';

    public const CATEGORY = 'category';

    public const PAYMENT_METHOD = 'payment_method';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function holderGone(): self
    {
        return new self('The Holder is not a Member of this Household.', self::HOLDER);
    }

    public static function categoryGone(): self
    {
        return new self('The Category is not in this Household.', self::CATEGORY);
    }

    public static function paymentMethodGone(): self
    {
        return new self('The Payment method is not in this Household.', self::PAYMENT_METHOD);
    }

    /**
     * Say what went wrong, for the person who asked for it.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            self::HOLDER => __('That Member is no longer in the Household. Choose another Holder.'),
            self::CATEGORY => __('That Category no longer exists. Choose another one.'),
            default => __('That Payment method no longer exists. Choose another one or leave it empty.'),
        };
    }
}
