<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Raised when protected data cannot be read or written safely.
 *
 * Protected data is never returned as garbage: it is either the real value or one of these.
 */
final class ProtectionException extends RuntimeException
{
    /**
     * The same problem as an error on a form, for the places where a person reads it: signing in, registering and setup.
     */
    public function asValidation(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => $this->getMessage()]);
    }

    public static function masterKeyMissing(): self
    {
        return new self(__('The master key is not set. Set ABONEMEN_MASTER_KEY in the environment; "php artisan master-key:generate" makes one.'));
    }

    public static function masterKeyInvalid(): self
    {
        return new self(__('The master key is not valid. It must be 32 random bytes, written as "base64:" followed by the key, as "php artisan master-key:generate" makes them.'));
    }

    public static function wrongMasterKey(): self
    {
        return new self(__('The master key does not match the one this data was protected with. Restore the original ABONEMEN_MASTER_KEY or the recovery key.'));
    }

    public static function unreadableValue(): self
    {
        return new self('A protected value could not be read. It was changed or damaged after it was stored, or it was protected with a different key (the master key may be the wrong one).');
    }

    public static function householdKeyNotLoaded(): self
    {
        return new self('The Household\'s data key was not loaded with this query, so its protected values cannot be read. Load the whole Household, or include data_key when selecting columns.');
    }

    public static function unknownHousehold(int $householdId): self
    {
        return new self("There is no Household with id {$householdId} to take a data key from.");
    }

    public static function recoveryKeyInvalid(): self
    {
        return new self('That is not a recovery key, or it has a typing mistake. It is fourteen groups of four letters and digits.');
    }

    public static function wrongRecoveryKey(): self
    {
        return new self('That recovery key does not belong to this instance. It may be an older one that was replaced.');
    }

    public static function noRecoveryKey(): self
    {
        return new self('No recovery key has been set up for this instance. Nothing can be recovered without one.');
    }

    public static function masterKeyCannotBeMade(): self
    {
        return new self(__('A new master key was not made, because this instance already holds protected data and a new key would make all of it unreadable. Restore the original ABONEMEN_MASTER_KEY, or get it back with "php artisan master-key:recover" and your recovery key.'));
    }

    public static function masterKeyNotSaved(): self
    {
        return new self(__('The master key could not be saved in the .env file. Make it writable, or run "php artisan master-key:generate --write" yourself.'));
    }

    public static function rotationFailed(?Throwable $previous = null): self
    {
        return new self('The keys could not be changed safely, so nothing was changed and the old master key still works.', 0, $previous);
    }
}
