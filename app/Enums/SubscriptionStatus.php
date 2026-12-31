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
     * Get the name of the icon that goes with the word, so that the status is never told by colour alone.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Trial => 'clock',
            self::Active => 'check-circle',
            self::Paused => 'pause-circle',
            self::Cancelled => 'x-circle',
            self::Ended => 'stop-circle',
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
