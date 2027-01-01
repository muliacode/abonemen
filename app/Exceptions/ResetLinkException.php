<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when an Instance Admin cannot make a reset link.
 */
final class ResetLinkException extends RuntimeException
{
    public const TOO_MANY = 'too_many';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /**
     * The admin made too many links in a short time.
     */
    public static function tooMany(): self
    {
        return new self('Too many reset links were made in a short time.', self::TOO_MANY);
    }

    /**
     * Say what went wrong, for the admin who asked for it.
     */
    public function userMessage(): string
    {
        return __('You made many reset links in a short time. Wait a little before you make another.');
    }
}
