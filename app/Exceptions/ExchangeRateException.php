<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when the exchange rates could not be fetched. It is caught where rates are fetched and never reaches a page.
 */
final class ExchangeRateException extends RuntimeException
{
    public static function unreachable(): self
    {
        return new self('The exchange-rate service could not be reached.');
    }

    public static function rateLimited(): self
    {
        return new self('The exchange-rate service asked us to slow down.');
    }

    public static function failed(int $status): self
    {
        return new self("The exchange-rate service answered with status {$status}.");
    }

    public static function malformed(): self
    {
        return new self('The exchange-rate service sent something that is not a list of rates.');
    }
}
