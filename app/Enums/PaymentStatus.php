<?php

namespace App\Enums;

/**
 * Where a stored Payment is: Due until someone confirms it as Paid or Skipped.
 */
enum PaymentStatus: string
{
    case Due = 'due';
    case Paid = 'paid';
    case Skipped = 'skipped';

    /**
     * Get the plain word for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Due => __('Due'),
            self::Paid => __('Paid'),
            self::Skipped => __('Skipped'),
        };
    }

    /**
     * Get the name of the icon that goes with the word, so that the status is never told by colour alone.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Due => 'clock',
            self::Paid => 'check-circle',
            self::Skipped => 'minus-circle',
        };
    }
}
