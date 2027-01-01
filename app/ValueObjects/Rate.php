<?php

namespace App\ValueObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Symfony\Component\Intl\Currencies;

/**
 * What one unit of a currency was worth in another, on the day the rate was published.
 *
 * It is the whole of a conversion: apply it to an amount to get the converted amount. A Paid Payment stores exactly
 * these three facts (the rate, the currency it converts to and the day it is from), so that it can be converted again
 * later at the rate it was converted at, whatever the rates have done since.
 */
final readonly class Rate
{
    /** How many decimals a rate keeps. Enough that a rate between two small currencies does not lose its digits. */
    public const SCALE = 12;

    /** @var numeric-string A positive plain decimal: units of the currency it converts to for one unit of the one it converts from */
    public string $value;

    /**
     * @param  string  $value  A positive plain decimal: units of $to for one unit of $from
     * @param  CarbonImmutable|null  $date  The day the rate was published; null for the identity rate of one currency
     */
    public function __construct(
        public string $from,
        public string $to,
        string $value,
        public ?CarbonImmutable $date = null,
    ) {
        if (! is_numeric($value) || ! preg_match('/^\d+(?:\.\d+)?$/', $value) || bccomp($value, '0', self::SCALE) <= 0) {
            throw new InvalidArgumentException("\"{$value}\" is not a positive decimal rate.");
        }

        $this->value = $value;
    }

    /**
     * The rate of a currency to itself: nothing to convert, and no day to be told.
     */
    public static function identity(string $currency): self
    {
        return new self($currency, $currency, '1');
    }

    /**
     * The same amount in the other currency, rounded half up to a whole minor unit of it.
     *
     * @throws InvalidArgumentException when the amount is not in the currency the rate converts from
     */
    public function apply(Money $amount): Money
    {
        if ($amount->currency !== $this->from) {
            throw new InvalidArgumentException("A rate from {$this->from} cannot convert {$amount->currency}.");
        }

        // Whole units of the new currency, then its own number of minor units: yen has none, euro two, dinar three.
        $shift = Currencies::getFractionDigits($this->to) - Currencies::getFractionDigits($this->from);
        $scaled = bcmul((string) $amount->minor, $this->value, self::SCALE);
        $scaled = $shift >= 0 ? bcmul($scaled, bcpow('10', (string) $shift), self::SCALE) : bcdiv($scaled, bcpow('10', (string) -$shift), self::SCALE);

        // Adding a half and cutting off the decimals rounds half a minor unit up (the amount is never negative).
        return Money::ofMinor((int) bcadd($scaled, '0.5', 0), $this->to);
    }

    public function isIdentity(): bool
    {
        return $this->from === $this->to;
    }
}
