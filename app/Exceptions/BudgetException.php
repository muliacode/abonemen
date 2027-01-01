<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a Budget cannot be set because of what the Household already has.
 */
final class BudgetException extends RuntimeException
{
    public const TAKEN = 'taken';

    public const UNKNOWN_TARGET = 'unknown_target';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /**
     * The whole Household, the Category or the Member already has a Budget: there is one for each, and it is changed, not doubled.
     */
    public static function taken(): self
    {
        return new self('There is already a Budget for this.', self::TAKEN);
    }

    /**
     * The Category or Member is not one of this Household's (or is gone by now).
     */
    public static function unknownTarget(): self
    {
        return new self('That Category or Member is not in this Household.', self::UNKNOWN_TARGET);
    }

    /**
     * Say what went wrong, for the person who asked for it.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            self::TAKEN => __('There is already a Budget for this. Change its amount instead.'),
            self::UNKNOWN_TARGET => __('That is no longer in this Household. Choose again.'),
            default => __('That could not be saved.'),
        };
    }
}
