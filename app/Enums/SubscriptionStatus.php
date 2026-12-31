<?php

namespace App\Enums;

/**
 * Where a Subscription is in its lifecycle. A new Subscription is Active; the lifecycle tickets add the ways to move
 * between the others.
 */
enum SubscriptionStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
    case Ended = 'ended';

    /**
     * Get the plain word for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Trial => __('Trial'),
            self::Active => __('Active'),
            self::Paused => __('Paused'),
            self::Cancelled => __('Cancelled'),
            self::Ended => __('Ended'),
        };
    }

    /**
     * Whether the next payment date moves forward by itself once it has passed.
     *
     * Only an Active Subscription pays on its cycle. A Trial, a Paused, a Cancelled and an Ended one have their own dates,
     * which their tickets keep.
     */
    public function advancesNextPaymentDate(): bool
    {
        return $this === self::Active;
    }
}
