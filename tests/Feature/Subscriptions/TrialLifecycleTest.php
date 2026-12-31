<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\LifecycleAction;
use App\Enums\SubscriptionStatus;
use App\Exceptions\LifecycleException;
use App\Models\Subscription;
use App\Support\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\TestCase;

/**
 * What cancelling a Trial means. Today is 10 March 2027 in the Household's time zone (Europe/Amsterdam).
 *
 * A Trial cancelled on or before its cancel-by date stops with its free period and costs nothing. One cancelled after it
 * is Cancelled when the free period ends and still pays the first period, whose end is derived but can be edited.
 */
class TrialLifecycleTest extends TestCase
{
    use BuildsSubscriptions, BuildsTrials, RefreshDatabase;

    private SubscriptionLifecycle $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
        $this->lifecycle = new SubscriptionLifecycle;
    }

    private function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    private function refusal(callable $attempt): LifecycleException
    {
        try {
            $attempt();
        } catch (LifecycleException $exception) {
            return $exception;
        }

        $this->fail('Expected the move to be refused.');
    }

    public function test_cancelling_before_the_cancel_by_date_needs_no_date_and_stops_the_trial_with_its_free_period(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12');

        $this->assertFalse($this->lifecycle->asksForDate($trial, LifecycleAction::Cancel));
        $this->assertNull($this->lifecycle->suggestedDate($trial, LifecycleAction::Cancel));

        $cancelled = $this->lifecycle->apply($trial, LifecycleAction::Cancel);

        // Still a Trial until the free period is over, and so never a cost; what happens at its end is now "stops".
        $this->assertSame(SubscriptionStatus::Trial, $cancelled->status);
        $this->assertFalse($cancelled->trial_converts);
        $this->assertNull($cancelled->ends_on);
        $this->assertFalse($cancelled->countsAsCostOn(CarbonImmutable::parse('2027-03-13')));
        $this->assertFalse($cancelled->countsAsCostOn(CarbonImmutable::parse('2027-03-15')));
        $this->assertNull($cancelled->firstPaidPrice());
        $this->assertSame([], $cancelled->cancelByDates(CarbonImmutable::parse('2027-03-10')));
    }

    public function test_the_cancel_by_date_itself_is_still_in_time(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-10');

        $this->assertTrue($this->lifecycle->cancelsTrialInTime($trial, LifecycleAction::Cancel));
        $this->assertSame([], $this->lifecycle->warnings($trial, LifecycleAction::Cancel));
        $this->assertFalse($this->lifecycle->apply($trial, LifecycleAction::Cancel)->trial_converts);
    }

    public function test_cancelling_after_the_cancel_by_date_asks_for_the_end_of_the_first_paid_period(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');

        $this->assertFalse($this->lifecycle->cancelsTrialInTime($trial, LifecycleAction::Cancel));
        $this->assertTrue($this->lifecycle->asksForDate($trial, LifecycleAction::Cancel));
        // A month after the free period ends: the first day it no longer counts.
        $this->assertSame('2027-04-14', $this->lifecycle->suggestedDate($trial, LifecycleAction::Cancel)->format('Y-m-d'));

        $cancelled = $this->lifecycle->apply($trial, LifecycleAction::Cancel, $this->date('2027-04-14'));

        // Not a cost while it is free; Cancelled, and a cost until its end, once the free period is over.
        $this->assertSame(SubscriptionStatus::Trial, $cancelled->status);
        $this->assertTrue($cancelled->trial_converts);
        $this->assertSame('2027-04-14', $cancelled->ends_on->toDateString());
        $this->assertFalse($cancelled->countsAsCostOn(CarbonImmutable::parse('2027-03-13')));
        $this->assertFalse($cancelled->willConvert());
    }

    public function test_the_derived_ends_on_follows_the_cycle_and_can_be_edited(): void
    {
        $yearly = $this->trial('2027-03-14', cancelBy: '2027-03-09', attributes: ['cycle_unit' => 'year']);

        $this->assertSame('2028-03-14', $this->lifecycle->suggestedDate($yearly, LifecycleAction::Cancel)->format('Y-m-d'));

        // Vendors differ: the person may choose another day, as long as it comes after the free period.
        $this->assertSame('2027-04-01', $this->lifecycle->apply($yearly, LifecycleAction::Cancel, $this->date('2027-04-01'))->ends_on->toDateString());
    }

    public function test_the_ends_on_date_must_come_after_the_free_period(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');

        $refusal = $this->refusal(fn () => $this->lifecycle->apply($trial, LifecycleAction::Cancel, $this->date('2027-03-14')));
        $this->assertSame(LifecycleException::DATE_NOT_AFTER_TRIAL_ENDS, $refusal->reason);
        $this->assertTrue($refusal->isAboutTheDate());

        $this->assertSame(LifecycleException::DATE_MISSING, $this->refusal(fn () => $this->lifecycle->apply($trial, LifecycleAction::Cancel))->reason);
        $this->assertSame(LifecycleException::DATE_NOT_AFTER_TODAY, $this->refusal(fn () => $this->lifecycle->apply($trial, LifecycleAction::Cancel, $this->date('2027-03-10')))->reason);

        $this->assertSame(SubscriptionStatus::Trial, $trial->fresh()->status);
        $this->assertNull($trial->fresh()->ends_on);
    }

    public function test_cancelling_too_late_warns_what_the_first_payment_is(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09', attributes: ['price_minor' => 999]);

        $warnings = $this->lifecycle->warnings($trial, LifecycleAction::Cancel);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('9.99', $warnings[0]);
        $this->assertStringContainsString('14 March 2027', $warnings[0]);
        $this->assertStringContainsString('9 March 2027', $warnings[0]);
    }

    public function test_a_trial_that_is_set_to_just_stop_has_nothing_to_cancel(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12', converts: false);

        $this->assertSame([LifecycleAction::Activate, LifecycleAction::End], $this->lifecycle->available($trial));

        $refusal = $this->refusal(fn () => $this->lifecycle->apply($trial, LifecycleAction::Cancel));
        $this->assertSame(LifecycleException::TRIAL_STOPS_ANYWAY, $refusal->reason);
        $this->assertNotSame('', $refusal->userMessage());
    }

    public function test_a_trial_cannot_be_cancelled_twice(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');
        $this->lifecycle->apply($trial, LifecycleAction::Cancel, $this->date('2027-04-14'));

        $this->assertSame(LifecycleException::NOT_ALLOWED, $this->refusal(fn () => $this->lifecycle->apply($trial, LifecycleAction::Cancel, $this->date('2027-04-20')))->reason);
        $this->assertSame([LifecycleAction::Activate, LifecycleAction::UndoCancel, LifecycleAction::End], $this->lifecycle->available($trial->fresh()));
    }

    public function test_a_late_cancellation_can_be_undone_and_the_trial_starts_billing_again(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');
        $this->lifecycle->apply($trial, LifecycleAction::Cancel, $this->date('2027-04-14'));

        $undone = $this->lifecycle->apply($trial->fresh(), LifecycleAction::UndoCancel);

        $this->assertSame(SubscriptionStatus::Trial, $undone->status);
        $this->assertNull($undone->ends_on);
        $this->assertTrue($undone->willConvert());
        $this->assertSame('2027-03-14', $undone->next_payment_date->toDateString());
    }

    public function test_only_a_trial_waiting_for_the_end_of_its_free_period_can_have_a_cancellation_undone(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12');

        $this->assertNotContains(LifecycleAction::UndoCancel, $this->lifecycle->available($trial));
        $this->assertSame(LifecycleException::NOT_ALLOWED, $this->refusal(fn () => $this->lifecycle->apply($trial, LifecycleAction::UndoCancel))->reason);
    }

    public function test_the_buttons_of_a_trial_follow_what_it_still_allows(): void
    {
        $this->assertSame(
            [LifecycleAction::Activate, LifecycleAction::Cancel, LifecycleAction::End],
            $this->lifecycle->available($this->trial('2027-03-14', cancelBy: '2027-03-12')),
        );
        $this->assertSame(
            [LifecycleAction::Activate, LifecycleAction::Cancel, LifecycleAction::End],
            $this->lifecycle->available($this->trial('2027-03-14', cancelBy: '2027-03-09')),
        );
    }

    public function test_making_a_trial_active_by_hand_drops_a_waiting_cancellation(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');
        $this->lifecycle->apply($trial, LifecycleAction::Cancel, $this->date('2027-04-14'));

        $active = $this->lifecycle->apply($trial->fresh(), LifecycleAction::Activate);

        $this->assertSame(SubscriptionStatus::Active, $active->status);
        $this->assertNull($active->ends_on);
    }

    public function test_ending_a_trial_by_hand_ends_it_today(): void
    {
        $ended = $this->lifecycle->apply($this->trial('2027-03-14'), LifecycleAction::End);

        $this->assertSame(SubscriptionStatus::Ended, $ended->status);
        $this->assertSame('2027-03-10', $ended->ends_on->toDateString());
    }

    public function test_a_trial_without_dates_still_moves_as_a_plain_status(): void
    {
        $plain = $this->subscription(['status' => SubscriptionStatus::Trial]);

        $this->assertTrue($this->lifecycle->asksForDate($plain, LifecycleAction::Cancel));
        $this->assertSame(SubscriptionStatus::Cancelled, $this->lifecycle->apply($plain, LifecycleAction::Cancel, $this->date('2027-04-01'))->status);
    }

    public function test_the_day_of_the_cancel_by_date_is_the_households_own_day(): void
    {
        // 23:30 in Amsterdam on the 9th is already the 10th in Auckland.
        $this->household->update(['timezone' => 'Pacific/Auckland']);
        $this->travelTo('2027-03-09 22:30:00');

        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');
        $trial->load('household');

        $this->assertFalse($this->lifecycle->cancelsTrialInTime($trial, LifecycleAction::Cancel));

        $this->household->update(['timezone' => 'America/Los_Angeles']);
        $this->assertTrue($this->lifecycle->cancelsTrialInTime(Subscription::find($trial->id), LifecycleAction::Cancel));
    }

    public function test_what_other_work_reads_about_a_trial(): void
    {
        $converting = $this->trial('2027-03-14', cancelBy: '2027-03-12', attributes: ['price_minor' => 1299]);

        $this->assertTrue($converting->willConvert());
        $this->assertSame('1299 EUR', $converting->firstPaidPrice()->minor.' '.$converting->firstPaidPrice()->currency);
        $this->assertSame(['trial' => '2027-03-12'], array_map(fn ($date) => $date->format('Y-m-d'), $converting->cancelByDates(CarbonImmutable::parse('2027-03-10'))));
        // Once the day has passed it is no longer ahead.
        $this->assertSame([], $converting->cancelByDates(CarbonImmutable::parse('2027-03-13')));

        $stopping = $this->trial('2027-03-14', cancelBy: '2027-03-12', converts: false);
        $this->assertFalse($stopping->willConvert());
        $this->assertNull($stopping->firstPaidPrice());
        $this->assertSame([], $stopping->cancelByDates(CarbonImmutable::parse('2027-03-10')));

        $active = $this->subscription();
        $this->assertFalse($active->willConvert());
        $this->assertNull($active->firstPaidPrice());
        $this->assertSame([], $active->cancelByDates(CarbonImmutable::parse('2027-03-10')));
    }

    public function test_the_first_paid_price_follows_a_price_change_before_the_free_period_ends(): void
    {
        $trial = $this->trial('2027-03-14', attributes: ['price_minor' => 1000]);
        $trial->prices()->update(['effective_from' => '2027-03-01']);
        $trial->prices()->create(['household_id' => $trial->household_id, 'effective_from' => '2027-03-12', 'price_minor' => 1200, 'currency' => 'USD']);

        $price = $trial->fresh()->firstPaidPrice();

        $this->assertSame([1200, 'USD'], [$price->minor, $price->currency]);
    }
}
