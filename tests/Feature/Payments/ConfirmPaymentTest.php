<?php

namespace Tests\Feature\Payments;

use App\Actions\Payments\ConfirmPayment;
use App\Actions\Subscriptions\RecordPriceChange;
use App\Enums\HouseholdRole;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Models\Payment;
use App\ValueObjects\Money;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * A Due Payment is marked as Paid, by default with the scheduled price, or Skipped, and a Paid one is never rewritten by a
 * later Price change.
 */
class ConfirmPaymentTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-04-12 12:00:00');
    }

    private function due(string $day = '2027-04-10', int $price = 999): Payment
    {
        return Payment::factory()->create(['subscription_id' => $this->subscription(['price_minor' => $price])->id, 'due_on' => $day]);
    }

    public function test_marking_as_paid_defaults_to_the_scheduled_price(): void
    {
        $payment = $this->due();

        app(ConfirmPayment::class)->paid($payment);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertSame(999, $payment->amount_minor);
        $this->assertSame('EUR', $payment->currency);
        $this->assertNotNull($payment->settled_at);
    }

    public function test_the_actual_amount_can_be_typed(): void
    {
        $payment = $this->due();

        app(ConfirmPayment::class)->paid($payment, Money::parse('10.89', 'EUR'));

        $this->assertSame(1089, $payment->fresh()->amount_minor);
    }

    public function test_the_scheduled_price_is_the_one_valid_on_the_payments_day(): void
    {
        $payment = $this->due('2027-04-10', 999);
        app(RecordPriceChange::class)->handle($payment->subscription, new DateTimeImmutable('2027-04-11'), Money::parse('15.00', 'EUR'));

        app(ConfirmPayment::class)->paid($payment);

        $this->assertSame(999, $payment->fresh()->amount_minor);
    }

    public function test_the_amount_is_stored_protected(): void
    {
        $payment = $this->due();
        app(ConfirmPayment::class)->paid($payment, Money::parse('10.89', 'EUR'));

        $stored = \DB::table('payments')->where('id', $payment->id)->value('amount_minor');

        $this->assertNotSame('1089', $stored);
        $this->assertStringNotContainsString('1089', (string) $stored);
    }

    public function test_a_paid_payment_is_never_rewritten_by_a_later_price_change(): void
    {
        $payment = $this->due('2027-04-10', 999);
        app(ConfirmPayment::class)->paid($payment, Money::parse('10.89', 'EUR'));

        // A change that starts before the payment's day, recorded afterwards, even in another currency.
        app(RecordPriceChange::class)->handle($payment->subscription, new DateTimeImmutable('2027-03-01'), Money::parse('25.00', 'USD'));
        app(RecordPriceChange::class)->handle($payment->subscription, new DateTimeImmutable('2027-04-12'), Money::parse('30.00', 'EUR'));

        $payment = $payment->fresh();
        $this->assertSame(1089, $payment->amount_minor);
        $this->assertSame('EUR', $payment->currency);
        $this->assertSame('10,89 EUR', $payment->amount()->format('nl'));
    }

    public function test_a_due_payment_follows_the_price_history_until_it_is_confirmed(): void
    {
        $payment = $this->due('2027-04-10', 999);
        app(RecordPriceChange::class)->handle($payment->subscription, new DateTimeImmutable('2027-04-01'), Money::parse('12.00', 'EUR'));

        $this->assertSame(1200, Payment::with('subscription.prices')->find($payment->id)->expected()->minor);
    }

    public function test_a_payment_can_be_skipped_and_has_no_amount(): void
    {
        $payment = $this->due();

        app(ConfirmPayment::class)->skip($payment);

        $payment->refresh();
        $this->assertSame(PaymentStatus::Skipped, $payment->status);
        $this->assertNull($payment->amount_minor);
        $this->assertNull($payment->amount());
    }

    public function test_a_paid_payment_can_be_given_another_amount(): void
    {
        $payment = $this->due();
        $confirm = app(ConfirmPayment::class);

        $confirm->paid($payment);
        $confirm->paid($payment, Money::parse('11.00', 'EUR'));

        $this->assertSame(1100, $payment->fresh()->amount_minor);
    }

    public function test_the_currency_of_a_payment_is_the_one_valid_on_its_day(): void
    {
        $payment = $this->due();

        app(ConfirmPayment::class)->paid($payment, Money::parse('11.00', 'USD'));

        $this->assertSame('EUR', $payment->fresh()->currency);
    }

    public function test_a_mistaken_tap_can_be_undone(): void
    {
        $paid = $this->due();
        $skipped = $this->due('2027-03-10');
        $confirm = app(ConfirmPayment::class);
        $confirm->paid($paid, Money::parse('10.89', 'EUR'));
        $confirm->skip($skipped);

        $confirm->reopen($paid);
        $confirm->reopen($skipped);

        foreach ([$paid, $skipped] as $payment) {
            $payment->refresh();
            $this->assertSame(PaymentStatus::Due, $payment->status);
            $this->assertNull($payment->amount_minor);
            $this->assertNull($payment->currency);
            $this->assertNull($payment->settled_at);
        }
    }

    public function test_a_skipped_payment_cannot_be_paid_nor_a_paid_one_skipped_until_it_is_reopened(): void
    {
        $confirm = app(ConfirmPayment::class);
        $skipped = $this->due();
        $paid = $this->due('2027-03-10');
        $confirm->skip($skipped);
        $confirm->paid($paid);

        $this->expectException(PaymentException::class);

        try {
            $confirm->paid($skipped);
        } finally {
            $this->assertSame(PaymentStatus::Skipped, $skipped->fresh()->status);

            try {
                $confirm->skip($paid);
            } catch (PaymentException) {
                $this->assertSame(PaymentStatus::Paid, $paid->fresh()->status);
            }
        }
    }

    public function test_a_due_payment_cannot_be_reopened(): void
    {
        $this->expectException(PaymentException::class);

        app(ConfirmPayment::class)->reopen($this->due());
    }

    public function test_only_an_owner_editor_or_the_holder_with_own_scope_may_confirm(): void
    {
        $payment = $this->due();
        $subscription = $payment->subscription;

        foreach ([HouseholdRole::Owner, HouseholdRole::Editor] as $role) {
            $this->assertTrue($this->userWith($role)->can('confirmPayment', $subscription), $role->value);
        }

        $this->assertFalse($this->userWith(HouseholdRole::Viewer)->can('confirmPayment', $subscription));
    }
}
