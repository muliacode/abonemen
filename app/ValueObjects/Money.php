<?php

namespace App\ValueObjects;

use InvalidArgumentException;
use Symfony\Component\Intl\Currencies;

final readonly class Money
{
    private function __construct(
        public int $minor,
        public string $currency,
    ) {
        //
    }

    /**
     * Wrap an amount that is already in integer minor units.
     */
    public static function ofMinor(int $minor, string $currency): self
    {
        self::fractionDigits($currency);

        if ($minor < 0) {
            throw new InvalidArgumentException('An amount of money cannot be negative.');
        }

        return new self($minor, $currency);
    }

    /**
     * Whether it is the same amount in the same currency.
     */
    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }

    /**
     * Multiply by a fraction, rounding half a minor unit up.
     */
    public function times(int $numerator, int $denominator): self
    {
        if ($numerator < 0 || $denominator < 1) {
            throw new InvalidArgumentException('Multiply by a non-negative numerator over a positive denominator.');
        }

        return new self(intdiv(2 * $this->minor * $numerator + $denominator, 2 * $denominator), $this->currency);
    }

    /**
     * Read a decimal amount such as "15.99" into integer minor units.
     *
     * The currency decides how many decimal places are allowed: 0 for JPY, 2 for EUR, 3 for KWD.
     */
    public static function parse(string $amount, string $currency): self
    {
        $digits = self::fractionDigits($currency);

        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $amount, $matches)) {
            throw new InvalidArgumentException("\"{$amount}\" is not a plain non-negative decimal amount.");
        }

        $whole = $matches[1];
        $fraction = $matches[2] ?? '';

        if (strlen($fraction) > $digits) {
            throw new InvalidArgumentException("{$currency} has {$digits} decimal places, got \"{$amount}\".");
        }

        return new self((int) ($whole.str_pad($fraction, $digits, '0')), $currency);
    }

    /**
     * Write the amount for a person to read, with its currency code: "15,99 EUR".
     *
     * Given a person's formats it reads as they chose; given only a language it reads as that language does, for
     * anyone who chose nothing. The code always follows the amount, so a figure is never shown without its meaning.
     */
    public function format(Formats|string $reader): string
    {
        return ($reader instanceof Formats ? $reader : Formats::automatic($reader))->money($this);
    }

    /**
     * Get how many decimal places the currency has: 0 for JPY, 2 for EUR, 3 for KWD.
     */
    public function decimals(): int
    {
        return self::fractionDigits($this->currency);
    }

    /**
     * Get the number of minor-unit digits of an ISO 4217 currency.
     */
    private static function fractionDigits(string $currency): int
    {
        if (! preg_match('/^[A-Z]{3}$/', $currency) || ! Currencies::exists($currency)) {
            throw new InvalidArgumentException("\"{$currency}\" is not an ISO 4217 currency code.");
        }

        return Currencies::getFractionDigits($currency);
    }
}
