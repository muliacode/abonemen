<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a Payment is asked to move in a way it cannot: confirming one that is Skipped, or one that no longer exists.
 */
final class PaymentException extends RuntimeException
{
    public static function notDue(): self
    {
        return new self('The Payment is not Due.');
    }

    public static function notSettled(): self
    {
        return new self('The Payment is still Due.');
    }

    /**
     * Say what went wrong, for the person who asked for it.
     */
    public function userMessage(): string
    {
        return __('That payment has already been changed. Reload the page to see where it stands.');
    }
}
