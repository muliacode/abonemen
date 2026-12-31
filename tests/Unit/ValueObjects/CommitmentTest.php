<?php

namespace Tests\Unit\ValueObjects;

use App\Enums\CycleUnit;
use App\ValueObjects\Commitment;
use App\ValueObjects\Cycle;
use App\ValueObjects\EarlyCancellationFee;
use App\ValueObjects\Money;
use App\ValueObjects\PriceHistory;
use App\ValueObjects\PricePoint;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CommitmentTest extends TestCase
{
    private function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    private function commitment(EarlyCancellationFee $fee, string $ends = '2027-01-15', ?int $renewal = null): Commitment
    {
        return new Commitment($this->date($ends), $renewal, $fee);
    }

    /**
     * 10.00 EUR every month from 15 July 2026, optionally with later steps given as [date, minor, currency].
     *
     * @param  list<array{string, int, string}>  $changes
     */
    private function fee(Commitment $commitment, string $cancelOn, array $changes = []): ?Money
    {
        $points = [new PricePoint($this->date('2026-07-15'), Money::ofMinor(1000, 'EUR'))];

        foreach ($changes as [$from, $minor, $currency]) {
            $points[] = new PricePoint($this->date($from), Money::ofMinor($minor, $currency));
        }

        return $commitment->expectedFee(new Cycle(1, CycleUnit::Month), $this->date('2026-07-15'), new PriceHistory($points), $this->date($cancelOn));
    }

    public function test_a_share_is_taken_of_the_payments_that_remain_inside_the_commitment(): void
    {
        // Ending on 15 October leaves the payments of 15 October, 15 November and 15 December: the one of 15 January starts a new term.
        $this->assertSame(1500, $this->fee($this->commitment(EarlyCancellationFee::percentageOfRemainingPayments(50)), '2026-10-15')->minor);
        $this->assertSame(3000, $this->fee($this->commitment(EarlyCancellationFee::percentageOfRemainingPayments(100)), '2026-10-15')->minor);
        $this->assertSame(2000, $this->fee($this->commitment(EarlyCancellationFee::percentageOfRemainingPayments(100)), '2026-10-16')->minor);
    }

    public function test_a_price_change_inside_the_commitment_prices_each_remaining_payment_on_its_own_date(): void
    {
        $fee = $this->fee($this->commitment(EarlyCancellationFee::percentageOfRemainingPayments(100)), '2026-10-15', [['2026-12-01', 1200, 'EUR']]);

        $this->assertSame(3200, $fee->minor);
    }

    public function test_a_price_change_before_the_cancel_date_applies_to_all_remaining_payments(): void
    {
        $fee = $this->fee($this->commitment(EarlyCancellationFee::percentageOfRemainingPayments(100)), '2026-10-15', [['2026-09-01', 1200, 'EUR']]);

        $this->assertSame(3600, $fee->minor);
    }

    public function test_a_fixed_fee_is_the_same_whatever_remains_and_keeps_its_own_currency(): void
    {
        $fee = $this->commitment(EarlyCancellationFee::fixed(Money::ofMinor(4500, 'EUR')));

        $this->assertSame('4500 EUR', $this->describe($this->fee($fee, '2026-08-01')));
        $this->assertSame('4500 EUR', $this->describe($this->fee($fee, '2027-01-14')));
        $this->assertSame('4500 EUR', $this->describe($this->fee($fee, '2026-10-15', [['2026-12-01', 1200, 'USD']])));
    }

    public function test_a_share_of_payments_in_more_than_one_currency_is_not_known(): void
    {
        $fee = $this->fee($this->commitment(EarlyCancellationFee::percentageOfRemainingPayments(100)), '2026-10-15', [['2026-12-01', 1200, 'USD']]);

        $this->assertNull($fee);
    }

    public function test_a_currency_switch_before_the_cancel_date_is_followed(): void
    {
        $fee = $this->fee($this->commitment(EarlyCancellationFee::percentageOfRemainingPayments(100)), '2026-10-15', [['2026-09-01', 1200, 'USD']]);

        $this->assertSame('3600 USD', $this->describe($fee));
    }

    public function test_ending_on_or_after_the_commitment_end_date_costs_nothing(): void
    {
        $commitment = $this->commitment(EarlyCancellationFee::fixed(Money::ofMinor(4500, 'EUR')));

        $this->assertFalse($commitment->containsEnd($this->date('2027-01-15')));
        $this->assertSame('0 EUR', $this->describe($this->fee($commitment, '2027-01-15')));
        $this->assertSame('0 EUR', $this->describe($this->fee($commitment, '2027-06-01')));
        $this->assertTrue($commitment->containsEnd($this->date('2027-01-14')));
    }

    public function test_it_rolls_over_by_the_renewal_length_once_its_last_day_has_passed(): void
    {
        $commitment = $this->commitment(EarlyCancellationFee::none(), '2027-03-10', 12);

        $this->assertSame('2027-03-10', $commitment->rolledOver($this->date('2027-03-09'))->format('Y-m-d'));
        $this->assertSame('2027-03-10', $commitment->rolledOver($this->date('2027-03-10'))->format('Y-m-d'), 'its last day is still the cancel-by date');
        $this->assertSame('2028-03-10', $commitment->rolledOver($this->date('2027-03-11'))->format('Y-m-d'));
        $this->assertSame('2030-03-10', $commitment->rolledOver($this->date('2029-06-01'))->format('Y-m-d'));
    }

    public function test_a_commitment_without_a_renewal_length_does_not_roll_over(): void
    {
        $this->assertSame('2027-03-10', $this->commitment(EarlyCancellationFee::none(), '2027-03-10')->rolledOver($this->date('2030-01-01'))->format('Y-m-d'));
    }

    public function test_a_month_end_keeps_its_day_in_longer_months(): void
    {
        $commitment = $this->commitment(EarlyCancellationFee::none(), '2027-01-31', 1);

        $this->assertSame('2027-02-28', $commitment->rolledOver($this->date('2027-02-01'))->format('Y-m-d'));
    }

    public function test_a_renewal_length_is_at_least_one_month(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->commitment(EarlyCancellationFee::none(), renewal: 0);
    }

    public function test_a_fee_is_stored_as_plain_values_and_read_back(): void
    {
        foreach ([EarlyCancellationFee::none(), EarlyCancellationFee::fixed(Money::ofMinor(4500, 'EUR')), EarlyCancellationFee::percentageOfRemainingPayments('12.5'), EarlyCancellationFee::percentageOfRemainingPayments(100)] as $fee) {
            $read = EarlyCancellationFee::fromArray($fee->toArray());

            $this->assertSame($fee->toArray(), $read->toArray());
            $this->assertSame($fee->kind(), $read->kind());
        }

        $this->assertSame('12.5', EarlyCancellationFee::percentageOfRemainingPayments('12.5')->percent());
        $this->assertSame('50', EarlyCancellationFee::percentageOfRemainingPayments(50)->percent());
        $this->assertTrue(EarlyCancellationFee::percentageOfRemainingPayments(100)->isAllRemainingPayments());
        $this->assertFalse(EarlyCancellationFee::percentageOfRemainingPayments(99)->isAllRemainingPayments());
    }

    public function test_something_that_was_not_stored_by_a_fee_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EarlyCancellationFee::fromArray(['type' => 'surprise']);
    }

    private function describe(?Money $money): string
    {
        return $money === null ? 'unknown' : $money->minor.' '.$money->currency;
    }
}
