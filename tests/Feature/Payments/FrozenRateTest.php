<?php

namespace Tests\Feature\Payments;

use App\Actions\Payments\ConfirmPayment;
use App\Enums\PaymentStatus;
use App\Models\ExchangeRate;
use App\Models\Payment;
use App\Support\ExchangeRates;
use App\Support\PlatformSettings;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * A Paid Payment keeps the rate it was converted at (ADR 0023), so that a past period never changes when rates move or the
 * Household changes its main currency. Statistics and Budgets read it through Payment::frozenRate() and convertedAmount().
 */
class FrozenRateTest extends TestCase
{
    use BuildsSubscriptions, FakesFrankfurter, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2026-02-03 12:00:00');
        $this->nothingMayBeRequested();
    }

    private function usdPayment(string $day = '2026-01-31'): Payment
    {
        return Payment::factory()->create([
            'subscription_id' => $this->subscription(['price_minor' => 1000, 'currency' => 'USD'])->id,
            'due_on' => $day,
        ]);
    }

    private function ratesAreOn(string $usd = '1.25'): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-30', 'rate' => $usd]);
    }

    public function test_paying_freezes_the_rate_into_the_main_currency_of_the_payments_day(): void
    {
        $this->ratesAreOn();
        // The Payment falls on a Saturday: Friday's rate is the latest on or before it.
        $payment = $this->usdPayment('2026-01-31');

        app(ConfirmPayment::class)->paid($payment);

        $payment->refresh();
        $this->assertSame(['0.800000000000000000', 'EUR', '2026-01-30'], [$payment->rate, $payment->rate_currency, $payment->rate_date->format('Y-m-d')]);
        // 10.00 USD / 1.25 = 8.00 EUR.
        $this->assertSame(800, $payment->convertedAmount()->minor);
        $this->assertSame('EUR', $payment->convertedAmount()->currency);
    }

    public function test_the_amount_that_was_really_paid_is_what_is_converted(): void
    {
        $this->ratesAreOn();
        $payment = $this->usdPayment();

        app(ConfirmPayment::class)->paid($payment, Money::parse('12.50', 'USD'));

        $this->assertSame(1000, $payment->fresh()->convertedAmount()->minor);
    }

    public function test_a_payment_in_the_main_currency_keeps_the_identity_rate(): void
    {
        $this->ratesAreOn();
        $payment = Payment::factory()->create(['subscription_id' => $this->subscription(['price_minor' => 999])->id, 'due_on' => '2026-01-31']);

        app(ConfirmPayment::class)->paid($payment);

        $payment->refresh();
        $this->assertSame(['1', 'EUR', null], [$payment->rate, $payment->rate_currency, $payment->rate_date?->format('Y-m-d')]);
        $this->assertSame(999, $payment->convertedAmount()->minor);
    }

    public function test_it_keeps_its_rate_when_rates_move_and_when_the_main_currency_changes(): void
    {
        $this->ratesAreOn('1.25');
        $payment = $this->usdPayment();
        app(ConfirmPayment::class)->paid($payment);

        // A newer, very different rate arrives, the rates are turned off, and the Household changes its main currency.
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-02-02', 'rate' => '2.00']);
        app(PlatformSettings::class)->setExchangeRates(false);
        $this->household->update(['main_currency' => 'GBP']);

        $payment->refresh();
        $this->assertSame(800, $payment->convertedAmount()->minor, 'The frozen rate is the one it was converted at, in the currency it was converted to.');
        $this->assertSame('EUR', $payment->convertedAmount()->currency);
        $this->assertSame('0.800000000000000000', $payment->rate);
    }

    public function test_correcting_the_amount_of_a_paid_payment_keeps_the_rate_it_already_has(): void
    {
        $this->ratesAreOn('1.25');
        $payment = $this->usdPayment();
        $confirm = app(ConfirmPayment::class);
        $confirm->paid($payment);

        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-02-02', 'rate' => '2.00']);
        $confirm->paid($payment, Money::parse('11.00', 'USD'));

        $payment->refresh();
        $this->assertSame('0.800000000000000000', $payment->rate);
        $this->assertSame(880, $payment->convertedAmount()->minor);
    }

    public function test_with_rates_off_nothing_is_frozen_and_nothing_is_requested(): void
    {
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-30', 'rate' => '1.25']);
        $payment = $this->usdPayment();

        app(ConfirmPayment::class)->paid($payment);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertSame([null, null, null], [$payment->rate, $payment->rate_currency, $payment->rate_date]);
        $this->assertNull($payment->frozenRate());
        $this->assertNull($payment->convertedAmount());
        $this->assertNothingRequested();
    }

    public function test_with_rates_off_a_payment_in_the_main_currency_keeps_no_identity_rate_either(): void
    {
        $payment = Payment::factory()->create(['subscription_id' => $this->subscription(['price_minor' => 999])->id, 'due_on' => '2026-01-31']);

        app(ConfirmPayment::class)->paid($payment);

        $payment->refresh();
        $this->assertSame([null, null, null], [$payment->rate, $payment->rate_currency, $payment->rate_date]);
    }

    public function test_a_currency_with_no_rate_is_paid_all_the_same_and_not_converted(): void
    {
        $this->ratesAreOn();
        $payment = Payment::factory()->create(['subscription_id' => $this->subscription(['price_minor' => 1000, 'currency' => 'CHF'])->id, 'due_on' => '2026-01-31']);

        app(ConfirmPayment::class)->paid($payment);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertNull($payment->rate);
    }

    public function test_reopening_forgets_the_rate_with_the_amount(): void
    {
        $this->ratesAreOn();
        $payment = $this->usdPayment();
        $confirm = app(ConfirmPayment::class);
        $confirm->paid($payment);

        $confirm->reopen($payment);

        $payment->refresh();
        $this->assertSame([null, null, null, null], [$payment->amount_minor, $payment->rate, $payment->rate_currency, $payment->rate_date]);
    }

    public function test_a_due_or_skipped_payment_has_no_frozen_rate(): void
    {
        $this->ratesAreOn();
        $payment = $this->usdPayment();
        app(ConfirmPayment::class)->skip($payment);

        $this->assertNull($payment->fresh()->frozenRate());
    }

    public function test_the_same_module_answers_for_statistics_and_budgets(): void
    {
        // Past periods that were never Paid Payments (Projected mode) are converted by date through the same one module.
        $this->ratesAreOn();

        $converted = app(ExchangeRates::class)->convert(Money::ofMinor(1000, 'USD'), 'EUR', CarbonImmutable::parse('2026-01-30'));

        $this->assertSame(800, $converted->money->minor);
    }
}
