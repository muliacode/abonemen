<?php

namespace Tests\Feature\Payments;

use App\Enums\HouseholdRole;
use App\Enums\PaymentStatus;
use App\Enums\TrackingMode;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * An Owner chooses how the Household tracks payments: Projected (the default) or Recorded. Recorded starts today with no
 * backfill, and going back keeps what is stored.
 */
class TrackingModeTest extends TestCase
{
    use BuildsPayments, BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-15 12:00:00');
    }

    private function settings(?User $user = null)
    {
        return Livewire::actingAs($user ?? $this->owner)->test('pages::households.edit', ['household' => $this->household]);
    }

    public function test_a_household_is_projected_by_default(): void
    {
        $this->assertSame(TrackingMode::Projected, Household::factory()->create()->tracking_mode);
        $this->assertSame(TrackingMode::Projected, $this->household->fresh()->tracking_mode);
        $this->assertFalse($this->household->isRecorded());
    }

    public function test_an_owner_chooses_recorded_and_it_starts_today(): void
    {
        $this->settings()
            ->assertSet('trackingMode', 'projected')
            ->set('trackingMode', 'recorded')
            ->call('updateHousehold')
            ->assertHasNoErrors();

        $household = $this->household->fresh();
        $this->assertSame(TrackingMode::Recorded, $household->tracking_mode);
        $this->assertSame('2027-03-15', $household->recorded_since->format('Y-m-d'));
    }

    public function test_the_switch_adds_what_is_charged_today_and_nothing_from_before(): void
    {
        $this->subscription(['cycle_start_date' => '2027-01-15', 'next_payment_date' => '2027-03-15']);

        $this->settings()->set('trackingMode', 'recorded')->call('updateHousehold');

        $this->assertSame(['2027-03-15'], $this->paymentDays());
    }

    public function test_switching_back_keeps_every_stored_payment(): void
    {
        $subscription = $this->subscription();
        foreach ([PaymentStatus::Due, PaymentStatus::Paid, PaymentStatus::Skipped] as $i => $status) {
            Payment::factory()->create(['subscription_id' => $subscription->id, 'due_on' => "2027-03-0{$i}", 'status' => $status]);
        }
        $this->household->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => '2027-03-01']);

        $this->settings()->set('trackingMode', 'projected')->call('updateHousehold')->assertHasNoErrors();

        $this->assertSame(TrackingMode::Projected, $this->household->fresh()->tracking_mode);
        $this->assertSame(3, Payment::count());
    }

    public function test_saving_the_other_settings_does_not_restart_recorded_mode(): void
    {
        $this->household->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => '2027-02-01', 'payments_through' => '2027-03-14']);

        $this->settings()->set('name', 'Renamed')->call('updateHousehold')->assertHasNoErrors();

        $household = $this->household->fresh();
        $this->assertSame('2027-02-01', $household->recorded_since->format('Y-m-d'));
        $this->assertSame('2027-03-14', $household->payments_through->format('Y-m-d'));
    }

    public function test_an_unknown_mode_is_refused(): void
    {
        $this->settings()->set('trackingMode', 'guessed')->call('updateHousehold')->assertHasErrors('trackingMode');

        $this->assertSame(TrackingMode::Projected, $this->household->fresh()->tracking_mode);
    }

    public function test_only_an_owner_can_choose(): void
    {
        foreach ([HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $user = $this->userWith($role);

            $this->settings($user)->set('trackingMode', 'recorded')->call('updateHousehold')->assertForbidden();
        }

        $this->assertSame(TrackingMode::Projected, $this->household->fresh()->tracking_mode);
    }

    public function test_the_two_modes_are_explained_in_plain_words(): void
    {
        $this->actingAs($this->owner)->get(route('households.edit', $this->household))
            ->assertOk()
            ->assertSee('How do you track payments?')
            ->assertSee('Projected')
            ->assertSee('Recorded')
            ->assertSee('worked out from each Subscription')
            ->assertSee('you confirm as paid')
            ->assertSee('earlier charges are not added');
    }

    public function test_the_mode_is_shown_read_only_to_those_who_cannot_change_it(): void
    {
        $this->household->update(['tracking_mode' => TrackingMode::Recorded]);

        $this->actingAs($this->userWith(HouseholdRole::Editor))->get(route('households.edit', $this->household))
            ->assertOk()
            ->assertSee('data-test="household-tracking-mode-value"', false)
            ->assertDontSee('data-test="household-tracking-mode"', false);
    }

    public function test_the_dashboard_totals_do_not_change_with_the_mode(): void
    {
        $this->subscription(['price_minor' => 1200, 'cycle_start_date' => '2027-03-20', 'next_payment_date' => '2027-03-20']);

        $projected = $this->actingAs($this->owner)->get(route('dashboard', $this->household))->assertOk()->assertDontSee('data-test="dashboard-calculated-note"', false);
        $text = fn ($response) => [
            'monthly' => preg_match('/data-test="dashboard-monthly"[^>]*>([^<]+)</', $response->getContent(), $m) ? trim($m[1]) : null,
            'due' => preg_match('/data-test="dashboard-due-this-month"[^>]*>([^<]+)</', $response->getContent(), $m) ? trim($m[1]) : null,
        ];
        $before = $text($projected);

        $this->record();
        $recorded = $this->actingAs($this->owner)->get(route('dashboard', $this->household))->assertOk()->assertSee('data-test="dashboard-calculated-note"', false);

        $this->assertNotNull($before['monthly']);
        $this->assertSame($before, $text($recorded));
    }

    public function test_overdue_payments_are_one_question_for_what_comes_next(): void
    {
        $subscription = $this->subscription();
        $other = $this->subscription(['holder_id' => $this->memberOf($this->owner)->id]);
        $elsewhere = Subscription::factory()->create();

        $old = Payment::factory()->create(['subscription_id' => $subscription->id, 'due_on' => '2027-03-10']);
        $older = Payment::factory()->create(['subscription_id' => $other->id, 'due_on' => '2027-03-01']);
        $today = Payment::factory()->create(['subscription_id' => $subscription->id, 'due_on' => '2027-03-15']); // due today
        Payment::factory()->create(['subscription_id' => $subscription->id, 'due_on' => '2027-03-12', 'status' => PaymentStatus::Paid, 'amount_minor' => 1, 'currency' => 'EUR']);
        Payment::factory()->create(['subscription_id' => $subscription->id, 'due_on' => '2027-03-13', 'status' => PaymentStatus::Skipped]);
        Payment::factory()->create(['subscription_id' => $elsewhere->id, 'due_on' => '2027-03-01']);

        $overdue = $this->household->overduePayments($this->owner);

        $this->assertSame([$older->id, $old->id], $overdue->pluck('id')->all());
        $this->assertSame(
            [$older->id, $old->id, $today->id],
            Payment::overdueOn($this->household->today()->addDay())->where('household_id', $this->household->id)->orderBy('due_on')->pluck('id')->all(),
        );
        $this->assertTrue($old->isOverdueOn($this->household->today()));
    }

    public function test_the_household_day_decides_what_is_overdue(): void
    {
        $this->household->update(['timezone' => 'Pacific/Auckland']);
        $payment = Payment::factory()->create(['subscription_id' => $this->subscription()->id, 'due_on' => '2027-03-15']);

        // 12:00 UTC on 15 March is already 01:00 on 16 March in Auckland.
        $this->assertSame([$payment->id], $this->household->overduePayments($this->owner)->pluck('id')->all());
        $this->assertSame([], $this->household->overduePayments($this->owner, new \DateTimeImmutable('2027-03-14 20:00:00 UTC'))->pluck('id')->all());
    }
}
