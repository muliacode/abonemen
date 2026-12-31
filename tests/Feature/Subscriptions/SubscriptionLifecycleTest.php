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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The lifecycle rules: which moves are allowed, what they ask for and what they change. Today is 10 March 2027 in the
 * Household's time zone (Europe/Amsterdam).
 */
class SubscriptionLifecycleTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    private SubscriptionLifecycle $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
        $this->lifecycle = new SubscriptionLifecycle;
    }

    private function in(SubscriptionStatus $status, array $attributes = []): Subscription
    {
        return $this->subscription(['status' => $status, ...$attributes]);
    }

    private function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    /**
     * @return array<string, array{SubscriptionStatus, list<SubscriptionStatus>}>
     */
    public static function allowedTransitions(): array
    {
        return [
            'trial' => [SubscriptionStatus::Trial, [SubscriptionStatus::Active, SubscriptionStatus::Cancelled, SubscriptionStatus::Ended]],
            'active' => [SubscriptionStatus::Active, [SubscriptionStatus::Paused, SubscriptionStatus::Cancelled, SubscriptionStatus::Ended]],
            'paused' => [SubscriptionStatus::Paused, [SubscriptionStatus::Active, SubscriptionStatus::Cancelled, SubscriptionStatus::Ended]],
            'cancelled' => [SubscriptionStatus::Cancelled, [SubscriptionStatus::Active, SubscriptionStatus::Ended]],
            'ended' => [SubscriptionStatus::Ended, []],
        ];
    }

    /**
     * @param  list<SubscriptionStatus>  $allowed
     */
    #[DataProvider('allowedTransitions')]
    public function test_exactly_the_agreed_transitions_are_allowed(SubscriptionStatus $from, array $allowed): void
    {
        foreach (SubscriptionStatus::cases() as $to) {
            $this->assertSame(in_array($to, $allowed, true), $this->lifecycle->canMove($from, $to), "{$from->value} to {$to->value}");
        }
    }

    public function test_an_active_subscription_offers_pause_cancel_and_end(): void
    {
        $subscription = $this->in(SubscriptionStatus::Active);

        $this->assertSame([LifecycleAction::Pause, LifecycleAction::Cancel, LifecycleAction::End], $this->lifecycle->available($subscription));
    }

    public function test_a_paused_one_offers_resume_cancel_and_end(): void
    {
        $subscription = $this->in(SubscriptionStatus::Paused, ['resume_on' => '2027-04-01']);

        $this->assertSame([LifecycleAction::Resume, LifecycleAction::Cancel, LifecycleAction::End], $this->lifecycle->available($subscription));
    }

    public function test_a_cancelled_one_offers_undo_before_its_end_date_and_only_end_after(): void
    {
        $subscription = $this->in(SubscriptionStatus::Cancelled, ['ends_on' => '2027-03-11']);
        $this->assertSame([LifecycleAction::UndoCancel, LifecycleAction::End], $this->lifecycle->available($subscription));

        $subscription->update(['ends_on' => '2027-03-10']);
        $this->assertSame([LifecycleAction::End], $this->lifecycle->available($subscription));
    }

    public function test_an_ended_one_offers_nothing(): void
    {
        $this->assertSame([], $this->lifecycle->available($this->in(SubscriptionStatus::Ended, ['ends_on' => '2027-03-01'])));
    }

    public function test_a_trial_offers_active_cancel_and_end(): void
    {
        $this->assertSame([LifecycleAction::Activate, LifecycleAction::Cancel, LifecycleAction::End], $this->lifecycle->available($this->in(SubscriptionStatus::Trial)));
    }

    public function test_any_other_move_is_refused_with_a_plain_message(): void
    {
        $cases = [
            [SubscriptionStatus::Active, LifecycleAction::Resume, 'Only a paused Subscription can be resumed.'],
            [SubscriptionStatus::Active, LifecycleAction::UndoCancel, 'Only a cancelled Subscription can have its cancellation undone.'],
            [SubscriptionStatus::Active, LifecycleAction::Activate, 'Only a trial can be marked as active.'],
            [SubscriptionStatus::Paused, LifecycleAction::Pause, 'Only an active Subscription can be paused.'],
            [SubscriptionStatus::Cancelled, LifecycleAction::Cancel, 'A Subscription that is already cancelled cannot be cancelled again.'],
            [SubscriptionStatus::Cancelled, LifecycleAction::Pause, 'Only an active Subscription can be paused.'],
            [SubscriptionStatus::Ended, LifecycleAction::End, 'An ended Subscription is final. To start again, copy it as a new Subscription.'],
            [SubscriptionStatus::Ended, LifecycleAction::UndoCancel, 'An ended Subscription is final. To start again, copy it as a new Subscription.'],
            [SubscriptionStatus::Ended, LifecycleAction::Resume, 'An ended Subscription is final. To start again, copy it as a new Subscription.'],
        ];

        foreach ($cases as [$from, $action, $message]) {
            $subscription = $this->in($from);

            try {
                $this->lifecycle->apply($subscription, $action, $this->date('2027-06-01'));
                $this->fail("{$from->value} should refuse {$action->value}");
            } catch (LifecycleException $exception) {
                $this->assertSame($message, $exception->userMessage());
            }

            $this->assertSame($from, $subscription->fresh()->status, 'nothing changed');
        }
    }

    public function test_pausing_needs_a_resume_date_after_today(): void
    {
        $subscription = $this->in(SubscriptionStatus::Active);

        foreach ([[null, LifecycleException::DATE_MISSING], ['2027-03-10', LifecycleException::DATE_NOT_AFTER_TODAY], ['2027-03-09', LifecycleException::DATE_NOT_AFTER_TODAY]] as [$date, $reason]) {
            try {
                $this->lifecycle->apply($subscription, LifecycleAction::Pause, $date ? $this->date($date) : null);
                $this->fail('A pause without a good resume date must be refused.');
            } catch (LifecycleException $exception) {
                $this->assertSame($reason, $exception->reason);
                $this->assertTrue($exception->isAboutTheDate());
            }
        }

        $paused = $this->lifecycle->apply($subscription, LifecycleAction::Pause, $this->date('2027-03-11'));

        $this->assertSame(SubscriptionStatus::Paused, $paused->status);
        $this->assertSame('2027-03-11', $paused->resume_on->toDateString());
    }

    public function test_cancelling_needs_an_ends_on_date_after_today(): void
    {
        $subscription = $this->in(SubscriptionStatus::Active);

        foreach ([[null, LifecycleException::DATE_MISSING], ['2027-03-10', LifecycleException::DATE_NOT_AFTER_TODAY]] as [$date, $reason]) {
            try {
                $this->lifecycle->apply($subscription, LifecycleAction::Cancel, $date ? $this->date($date) : null);
                $this->fail('A cancellation without a good end date must be refused.');
            } catch (LifecycleException $exception) {
                $this->assertSame($reason, $exception->reason);
            }
        }

        $cancelled = $this->lifecycle->apply($subscription, LifecycleAction::Cancel, $this->date('2027-04-01'));

        $this->assertSame(SubscriptionStatus::Cancelled, $cancelled->status);
        $this->assertSame('2027-04-01', $cancelled->ends_on->toDateString());
    }

    public function test_today_is_the_households_day_not_the_servers(): void
    {
        // 23:30 UTC on the 9th is already the 10th in Amsterdam, so "after today" starts on the 11th.
        $this->travelTo('2027-03-09 23:30:00');
        $subscription = $this->in(SubscriptionStatus::Active);

        $this->expectException(LifecycleException::class);

        $this->lifecycle->apply($subscription, LifecycleAction::Cancel, $this->date('2027-03-10'));
    }

    public function test_pausing_a_cancelled_one_or_cancelling_a_paused_one_moves_the_dates_with_it(): void
    {
        $paused = $this->in(SubscriptionStatus::Paused, ['resume_on' => '2027-04-01']);

        $cancelled = $this->lifecycle->apply($paused, LifecycleAction::Cancel, $this->date('2027-05-01'));

        $this->assertSame(SubscriptionStatus::Cancelled, $cancelled->status);
        $this->assertNull($cancelled->resume_on);
        $this->assertSame('2027-05-01', $cancelled->ends_on->toDateString());
    }

    public function test_resuming_goes_back_to_active_and_clears_the_resume_date(): void
    {
        $subscription = $this->in(SubscriptionStatus::Paused, ['resume_on' => '2027-04-01', 'next_payment_date' => '2027-03-20', 'cycle_start_date' => '2027-03-20']);

        $resumed = $this->lifecycle->apply($subscription, LifecycleAction::Resume);

        $this->assertSame(SubscriptionStatus::Active, $resumed->status);
        $this->assertNull($resumed->resume_on);
        $this->assertSame('2027-03-20', $resumed->next_payment_date->toDateString());
    }

    public function test_coming_back_to_active_brings_a_passed_payment_date_up_to_date(): void
    {
        $subscription = $this->in(SubscriptionStatus::Paused, ['resume_on' => '2027-04-01', 'next_payment_date' => '2027-01-15', 'cycle_start_date' => '2027-01-15']);

        $resumed = $this->lifecycle->apply($subscription, LifecycleAction::Resume);

        $this->assertSame('2027-03-15', $resumed->next_payment_date->toDateString());
    }

    public function test_a_subscription_renewed_by_hand_keeps_its_renew_by_date(): void
    {
        $subscription = $this->in(SubscriptionStatus::Paused, ['resume_on' => '2027-04-01', 'renews_automatically' => false, 'next_payment_date' => '2027-01-15', 'cycle_start_date' => '2027-01-15']);

        $this->assertSame('2027-01-15', $this->lifecycle->apply($subscription, LifecycleAction::Resume)->next_payment_date->toDateString());
    }

    public function test_a_cancellation_is_undone_before_its_end_date_but_not_on_or_after_it(): void
    {
        $subscription = $this->in(SubscriptionStatus::Cancelled, ['ends_on' => '2027-03-11']);

        $undone = $this->lifecycle->apply($subscription, LifecycleAction::UndoCancel);

        $this->assertSame(SubscriptionStatus::Active, $undone->status);
        $this->assertNull($undone->ends_on);

        $late = $this->in(SubscriptionStatus::Cancelled, ['ends_on' => '2027-03-10']);

        try {
            $this->lifecycle->apply($late, LifecycleAction::UndoCancel);
            $this->fail('A cancellation cannot be undone on its end date.');
        } catch (LifecycleException $exception) {
            $this->assertSame(LifecycleException::TOO_LATE_TO_UNDO, $exception->reason);
            $this->assertFalse($exception->isAboutTheDate());
        }

        $this->assertSame(SubscriptionStatus::Cancelled, $late->fresh()->status);
    }

    public function test_ending_by_hand_records_the_day_it_ended(): void
    {
        $fromActive = $this->lifecycle->apply($this->in(SubscriptionStatus::Active), LifecycleAction::End);
        $this->assertSame(SubscriptionStatus::Ended, $fromActive->status);
        $this->assertSame('2027-03-10', $fromActive->ends_on->toDateString());

        $early = $this->lifecycle->apply($this->in(SubscriptionStatus::Cancelled, ['ends_on' => '2027-06-01']), LifecycleAction::End);
        $this->assertSame('2027-03-10', $early->ends_on->toDateString());

        $paused = $this->lifecycle->apply($this->in(SubscriptionStatus::Paused, ['resume_on' => '2027-06-01']), LifecycleAction::End);
        $this->assertNull($paused->resume_on);
    }

    public function test_a_trial_can_be_marked_active_cancelled_or_ended(): void
    {
        $this->assertSame(SubscriptionStatus::Active, $this->lifecycle->apply($this->in(SubscriptionStatus::Trial), LifecycleAction::Activate)->status);
        $this->assertSame(SubscriptionStatus::Cancelled, $this->lifecycle->apply($this->in(SubscriptionStatus::Trial), LifecycleAction::Cancel, $this->date('2027-04-01'))->status);
        $this->assertSame(SubscriptionStatus::Ended, $this->lifecycle->apply($this->in(SubscriptionStatus::Trial), LifecycleAction::End)->status);
    }

    public function test_a_move_made_from_a_stale_page_is_refused_against_what_is_stored(): void
    {
        $subscription = $this->in(SubscriptionStatus::Active);
        $stale = Subscription::find($subscription->id);

        $this->lifecycle->apply($subscription, LifecycleAction::End);

        $this->expectException(LifecycleException::class);

        // The copy in memory still says Active, but it has ended since.
        $this->lifecycle->apply($stale, LifecycleAction::Pause, $this->date('2027-04-01'));
    }

    public function test_it_suggests_a_date_for_the_moves_that_ask_for_one(): void
    {
        $subscription = $this->in(SubscriptionStatus::Active, ['next_payment_date' => '2027-03-25']);

        $this->assertSame('2027-04-10', $this->lifecycle->suggestedDate($subscription, LifecycleAction::Pause)->toDateString());
        $this->assertSame('2027-03-25', $this->lifecycle->suggestedDate($subscription, LifecycleAction::Cancel)->toDateString());
        $this->assertNull($this->lifecycle->suggestedDate($subscription, LifecycleAction::End));

        $subscription->update(['next_payment_date' => '2027-03-10']);
        $this->assertSame('2027-03-11', $this->lifecycle->suggestedDate($subscription, LifecycleAction::Cancel)->toDateString());

        foreach ([LifecycleAction::Pause, LifecycleAction::Cancel] as $action) {
            $this->lifecycle->check($subscription, $action, $this->lifecycle->suggestedDate($subscription, $action));
        }
    }

    public function test_there_is_a_place_for_warnings_and_it_is_empty_for_now(): void
    {
        $this->assertSame([], $this->lifecycle->warnings($this->in(SubscriptionStatus::Active), LifecycleAction::Cancel));
    }

    public function test_a_cancelled_subscription_counts_as_a_cost_until_its_end_date(): void
    {
        $today = CarbonImmutable::parse('2027-03-10');
        $active = $this->in(SubscriptionStatus::Active);
        $cancelledLater = $this->in(SubscriptionStatus::Cancelled, ['ends_on' => '2027-03-11']);
        $cancelledToday = $this->in(SubscriptionStatus::Cancelled, ['ends_on' => '2027-03-10']);
        $paused = $this->in(SubscriptionStatus::Paused, ['resume_on' => '2027-04-01']);
        $trial = $this->in(SubscriptionStatus::Trial);
        $ended = $this->in(SubscriptionStatus::Ended, ['ends_on' => '2027-03-01']);

        $this->assertTrue($active->countsAsCostOn($today));
        $this->assertTrue($cancelledLater->countsAsCostOn($today));
        $this->assertFalse($cancelledToday->countsAsCostOn($today));
        $this->assertFalse($paused->countsAsCostOn($today));
        $this->assertFalse($trial->countsAsCostOn($today));
        $this->assertFalse($ended->countsAsCostOn($today));

        // The query and the single Subscription agree.
        $counted = Subscription::query()->countingAsCostOn($today)->pluck('id')->all();
        sort($counted);
        $this->assertSame([$active->id, $cancelledLater->id], $counted);
    }
}
