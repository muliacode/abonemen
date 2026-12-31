<?php

namespace App\ValueObjects;

use InvalidArgumentException;

/**
 * What cancelling inside a Commitment is expected to cost.
 */
final readonly class EarlyCancellationFee
{
    /**
     * @param  int  $hundredthsOfPercent  A share of the remaining payments, 10000 being 100%.
     */
    private function __construct(
        private ?Money $fixed,
        private int $hundredthsOfPercent,
    ) {
        //
    }

    public static function none(): self
    {
        return new self(null, 0);
    }

    public static function fixed(Money $amount): self
    {
        return new self($amount, 0);
    }

    /**
     * A share of the payments still to be made inside the Commitment, from 0 to 100 percent
     * with up to two decimals, such as 50 or "12.5". Pass decimals as a string to avoid float rounding.
     */
    public static function percentageOfRemainingPayments(int|string $percent): self
    {
        if (! preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', (string) $percent, $matches)) {
            throw new InvalidArgumentException("\"{$percent}\" is not a percentage with at most two decimals.");
        }

        $hundredths = (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        if ($hundredths > 10000) {
            throw new InvalidArgumentException('A percentage fee is between 0 and 100.');
        }

        return new self(null, $hundredths);
    }

    /**
     * Read a fee back from what toArray() wrote.
     *
     * @param  array<string, mixed>  $stored
     *
     * @throws InvalidArgumentException when it is not a fee that was stored
     */
    public static function fromArray(array $stored): self
    {
        return match ($stored['type'] ?? null) {
            'none' => self::none(),
            'fixed' => self::fixed(Money::ofMinor((int) $stored['minor'], (string) $stored['currency'])),
            'share' => self::fromHundredths((int) $stored['hundredths']),
            default => throw new InvalidArgumentException('That is not a stored early-cancellation fee.'),
        };
    }

    /**
     * Get the fee as plain values to store (protected, ADR 0005): the kind, and the one value that kind needs.
     *
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return match ($this->kind()) {
            'fixed' => ['type' => 'fixed', 'minor' => $this->fixed->minor, 'currency' => $this->fixed->currency],
            'share' => ['type' => 'share', 'hundredths' => $this->hundredthsOfPercent],
            default => ['type' => 'none'],
        };
    }

    /**
     * Say which of the three it is: "none", "fixed" or "share" of the remaining payments.
     */
    public function kind(): string
    {
        return match (true) {
            $this->fixed !== null => 'fixed',
            $this->hundredthsOfPercent > 0 => 'share',
            default => 'none',
        };
    }

    /**
     * Get the fixed amount, or null when the fee is not a fixed amount.
     */
    public function fixedAmount(): ?Money
    {
        return $this->fixed;
    }

    /**
     * Get the share as it is typed, such as "50" or "12.5", or null when the fee is not a share.
     */
    public function percent(): ?string
    {
        if ($this->kind() !== 'share') {
            return null;
        }

        $whole = intdiv($this->hundredthsOfPercent, 100);
        $fraction = rtrim(str_pad((string) ($this->hundredthsOfPercent % 100), 2, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? (string) $whole : "{$whole}.{$fraction}";
    }

    /**
     * Whether the fee is every payment that remains, which cancelling on the commitment end date avoids.
     */
    public function isAllRemainingPayments(): bool
    {
        return $this->hundredthsOfPercent === 10000;
    }

    /**
     * Work out what cancelling costs when the remaining payments are not all the same price, because a Price change
     * falls inside the Commitment: the share is taken of their sum.
     *
     * A fixed fee does not depend on them. A share cannot be added up across currencies, so when the payments are not
     * all in one currency the answer is null: it is not known. When no payment remains the cost is nothing, in the
     * currency of the fallback (the price at the date of cancelling).
     *
     * @param  list<Money>  $payments  The payments that remain, one per payment date
     */
    public function costOf(array $payments, Money $fallback): ?Money
    {
        if ($this->fixed !== null) {
            return $this->fixed;
        }

        $currencies = array_unique(array_map(fn (Money $payment) => $payment->currency, $payments));

        if (count($currencies) > 1) {
            return null;
        }

        $total = Money::ofMinor(array_sum(array_map(fn (Money $payment) => $payment->minor, $payments)), $currencies[0] ?? $fallback->currency);

        return $total->times($this->hundredthsOfPercent, 10000);
    }

    private static function fromHundredths(int $hundredths): self
    {
        if ($hundredths < 0 || $hundredths > 10000) {
            throw new InvalidArgumentException('A percentage fee is between 0 and 100.');
        }

        return new self(null, $hundredths);
    }

    /**
     * Work out what cancelling costs, given the price of one payment and how many remain.
     */
    public function cost(Money $payment, int $paymentsRemaining): Money
    {
        if ($paymentsRemaining < 0) {
            throw new InvalidArgumentException('The number of remaining payments cannot be negative.');
        }

        return $this->fixed ?? $payment->times($paymentsRemaining * $this->hundredthsOfPercent, 10000);
    }
}
