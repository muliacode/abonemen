<?php

namespace App\ValueObjects;

use InvalidArgumentException;

/**
 * One published exchange rate: on a day, one unit of the base currency was worth this many units of the quote currency.
 *
 * The value is kept as the plain decimal text it arrived as, never as a float, so that it is stored and multiplied exactly.
 */
final readonly class RateQuote
{
    /** @var numeric-string A positive plain decimal such as "1.0585" */
    public string $value;

    /**
     * @param  string  $date  A calendar day, Y-m-d
     * @param  string  $value  A positive plain decimal such as "1.0585"
     */
    public function __construct(
        public string $base,
        public string $quote,
        public string $date,
        string $value,
    ) {
        if (! preg_match('/^[A-Z]{3}$/', $base) || ! preg_match('/^[A-Z]{3}$/', $quote) || $base === $quote) {
            throw new InvalidArgumentException('A rate is between two different three-letter currency codes.');
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $day) || ! checkdate((int) $day[2], (int) $day[3], (int) $day[1])) {
            throw new InvalidArgumentException("\"{$date}\" is not a calendar day.");
        }

        if (! is_numeric($value) || ! preg_match('/^\d+(?:\.\d+)?$/', $value) || bccomp($value, '0', Rate::SCALE) <= 0) {
            throw new InvalidArgumentException("\"{$value}\" is not a positive decimal rate.");
        }

        // No real rate has more than a dozen whole digits; refusing them keeps a bogus answer from overflowing the column.
        if (strlen(explode('.', $value)[0]) > 12) {
            throw new InvalidArgumentException("\"{$value}\" is not a plausible rate.");
        }

        $this->value = $value;
    }
}
