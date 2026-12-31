<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a change to a Household's Categories or Payment methods would break one of the rules that keep them usable.
 */
final class ListItemException extends RuntimeException
{
    public const NAME_TAKEN = 'name_taken';

    public const FALLBACK = 'fallback';

    private function __construct(string $message, public readonly string $reason, public readonly ?string $name = null)
    {
        parent::__construct($message);
    }

    /**
     * Another Category, or another Payment method, already goes by this name in the Household.
     */
    public static function nameTaken(string $name): self
    {
        return new self("There is already one called \"{$name}\".", self::NAME_TAKEN, $name);
    }

    /**
     * The Category Subscriptions fall back to cannot be deleted: they would have nowhere to go.
     */
    public static function fallback(): self
    {
        return new self('The Category that Subscriptions fall back to cannot be deleted.', self::FALLBACK);
    }

    /**
     * Say what went wrong, for the person who asked for it.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            self::NAME_TAKEN => __('There is already one called :name. Choose a different name.', ['name' => $this->name]),
            self::FALLBACK => __('Subscriptions without a Category are kept here, so it cannot be deleted. You can rename it.'),
            default => __('That could not be saved.'),
        };
    }
}
