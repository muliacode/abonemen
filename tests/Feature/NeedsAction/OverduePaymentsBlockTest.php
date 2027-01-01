<?php

namespace Tests\Feature\NeedsAction;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\NeedsActionKind;
use App\Enums\PaymentStatus;
use App\Enums\PermissionScope;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Payment;
use App\Models\User;
use App\Support\NeedsAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\TestCase;

/**
 * Overdue Payments on the dashboard's "Needs your attention" list: Recorded mode only, one line per Subscription, the
 * answer one tap away, and cut off with a link to the "To confirm" page when there are many.
 *
 * The Household is in Europe/Amsterdam; it is 13:00 on 10 March 2027 there.
 */
class OverduePaymentsBlockTest extends TestCase
{
    use BuildsPayments, BuildsSubscriptions, BuildsTrials, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
        $this->household->update(['tracking_mode' => 'recorded', 'recorded_since' => '2027-01-01']);
    }

    /**
     * @param  array<string, mixed>  $subscription
     * @param  array<string, mixed>  $payment
     */
    private function overdue(string $day, array $subscription = [], array $payment = []): Payment
    {
        $subscription = $payment['subscription_id'] ?? $this->subscription(['name' => 'Netflix', 'price_minor' => 1299, 'currency' => 'EUR', ...$subscription])->id;
        unset($payment['subscription_id']);

        return Payment::factory()->create(['subscription_id' => $subscription, 'due_on' => $day, ...$payment]);
    }

    private function block(?User $user = null)
    {
        return Livewire::actingAs($user ?? $this->owner)->test('needs-action', ['household' => $this->household]);
    }

    public function test_an_overdue_payment_is_on_the_dashboard_and_asks_if_it_went_through(): void
    {
        $this->overdue('2027-03-03');

        $this->actingAs($this->owner)->get(route('dashboard', $this->household))
            ->assertOk()
            ->assertSee('Needs your attention')
            ->assertSee('Payment of 12.99 EUR for Netflix was due on 3 March. Did it go through?')
            ->assertSee('data-kind="payment-overdue"', false);
    }

    public function test_a_payment_due_today_is_not_overdue_and_a_confirmed_one_is_not_asked_about(): void
    {
        $this->overdue('2027-03-10');
        $this->overdue('2027-03-01', payment: ['status' => PaymentStatus::Paid, 'amount_minor' => 1299, 'currency' => 'EUR']);
        $this->overdue('2027-03-02', payment: ['status' => PaymentStatus::Skipped]);

        $this->block()->assertDontSee('Needs your attention');
    }

    public function test_it_stays_listed_until_it_is_paid_or_skipped_however_long_ago_it_was_due(): void
    {
        $this->overdue('2026-11-03');

        $this->block()->assertSee('Payment of 12.99 EUR for Netflix was due on 3 November 2026. Did it go through?');
    }

    public function test_the_payment_can_be_marked_paid_where_it_stands(): void
    {
        $payment = $this->overdue('2027-03-03');

        $this->block()
            ->assertSee('Mark as paid')
            ->call('pay', $payment->id)
            ->assertSee('Marked as paid.')
            ->assertDontSee('Did it go through?');

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertSame(1299, $payment->amount_minor);
    }

    public function test_the_payment_can_be_skipped_where_it_stands(): void
    {
        $payment = $this->overdue('2027-03-03');

        $this->block()
            ->assertSee('Skip')
            ->call('skip', $payment->id)
            ->assertSee('Skipped.')
            ->assertDontSee('Did it go through?');

        $this->assertSame(PaymentStatus::Skipped, $payment->fresh()->status);
    }

    public function test_a_payment_settled_by_someone_else_in_the_meantime_says_so_and_changes_nothing(): void
    {
        $payment = $this->overdue('2027-03-03');
        $block = $this->block();

        $payment->forceFill(['status' => PaymentStatus::Skipped])->save();

        $block->call('pay', $payment->id)->assertSee('That payment has already been changed.');

        $this->assertSame(PaymentStatus::Skipped, $payment->fresh()->status);
    }

    public function test_nothing_appears_for_a_household_in_projected_mode(): void
    {
        $this->overdue('2027-03-03');
        $this->household->update(['tracking_mode' => 'projected']);

        $this->block()->assertDontSee('Needs your attention')->assertDontSee('Did it go through?');
        $this->assertSame([], app(NeedsAction::class)->forUser($this->owner, $this->household->fresh()));
    }

    public function test_switching_back_to_projected_removes_the_overdue_items_and_switching_to_recorded_again_brings_them_back(): void
    {
        $this->overdue('2027-03-03');
        $this->assertCount(1, app(NeedsAction::class)->forUser($this->owner, $this->household->fresh()));

        $this->backToProjected();
        $this->assertSame([], app(NeedsAction::class)->forUser($this->owner, $this->household->fresh()));

        $this->household->fresh()->update(['tracking_mode' => 'recorded']);
        $this->assertCount(1, app(NeedsAction::class)->forUser($this->owner, $this->household->fresh()));
    }

    public function test_several_overdue_payments_of_one_subscription_are_one_line_that_leads_to_the_to_confirm_page(): void
    {
        $subscription = $this->subscription(['name' => 'Netflix', 'price_minor' => 1299, 'currency' => 'EUR']);

        foreach (['2027-01-03', '2027-02-03', '2027-03-03'] as $day) {
            $this->overdue($day, payment: ['subscription_id' => $subscription->id]);
        }

        $block = $this->block();

        $block->assertSee('3 payments of Netflix are overdue, the oldest was due on 3 January. Did they go through?')
            ->assertSee('Review payments')
            ->assertSee(route('payments.index', $this->household), false)
            ->assertDontSee('Mark as paid');

        $this->assertSame(1, substr_count($block->html(), 'data-test="needs-action-item"'));
    }

    public function test_the_overdue_lines_are_cut_off_with_a_link_to_the_to_confirm_page(): void
    {
        foreach (range(1, 7) as $number) {
            $this->overdue('2027-03-0'.$number, ['name' => "Service {$number}"]);
        }

        $block = $this->block();
        $this->assertSame(5, substr_count($block->html(), 'data-test="needs-action-item"'));

        $block->assertSee('And 2 more payments to confirm')
            ->assertSee('Service 1')
            ->assertSee('Service 5')
            ->assertDontSee('Service 6')
            ->assertSee(route('payments.index', $this->household), false);
    }

    public function test_the_cap_counts_payments_not_lines_and_says_one_in_the_singular(): void
    {
        foreach (range(1, 6) as $number) {
            $this->overdue('2027-03-0'.$number, ['name' => "Service {$number}"]);
        }

        $this->block()->assertSee('And 1 more payment to confirm');
    }

    public function test_no_more_line_is_shown_when_everything_fits(): void
    {
        foreach (range(1, 5) as $number) {
            $this->overdue('2027-03-0'.$number, ['name' => "Service {$number}"]);
        }

        $this->block()->assertDontSee('more payment');
    }

    public function test_a_deadline_and_an_overdue_payment_of_one_subscription_are_both_listed(): void
    {
        $trial = $this->trial('2027-03-12', '2027-03-12', attributes: ['name' => 'Streamflix', 'price_minor' => 500, 'currency' => 'EUR']);
        $this->overdue('2027-03-05', payment: ['subscription_id' => $trial->id]);

        $items = app(NeedsAction::class)->forUser($this->owner, $this->household->fresh());

        $this->assertSame([NeedsActionKind::PaymentOverdue, NeedsActionKind::TrialCancelBy], array_map(fn ($item) => $item->kind, $items));
        $this->assertSame([$trial->id, $trial->id], array_map(fn ($item) => $item->subscription->id, $items));

        $this->block()
            ->assertSee('Payment of 5.00 EUR for Streamflix was due on 5 March. Did it go through?')
            ->assertSee('Cancel by 12 March to avoid being charged.');
    }

    public function test_the_overdue_payment_of_an_ended_subscription_is_still_asked_about(): void
    {
        $this->overdue('2027-03-03', ['status' => SubscriptionStatus::Ended]);

        $this->block()->assertSee('Did it go through?');
    }

    public function test_a_viewer_sees_the_question_but_has_no_button_to_answer_it(): void
    {
        $payment = $this->overdue('2027-03-03');
        $viewer = $this->userWith(HouseholdRole::Viewer);

        $this->block($viewer)
            ->assertSee('Did it go through?')
            ->assertDontSee('Mark as paid')
            ->assertSee('Open Subscription')
            ->call('pay', $payment->id)
            ->assertForbidden();

        $this->block($viewer)->call('skip', $payment->id)->assertForbidden();
        $this->assertSame(PaymentStatus::Due, $payment->fresh()->status);
    }

    public function test_an_editor_answers_it(): void
    {
        $payment = $this->overdue('2027-03-03');

        $this->block($this->userWith(HouseholdRole::Editor))->call('pay', $payment->id)->assertHasNoErrors();

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_a_holder_with_own_scope_is_asked_about_and_answers_only_what_they_hold(): void
    {
        $user = User::factory()->create();
        $member = $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'contributor', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo([
            Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Own), 'web'),
            Permission::findOrCreate(HouseholdPermission::WriteData->named(PermissionScope::Own), 'web'),
        ]);
        $user->assignHouseholdRole($this->household, 'contributor');
        $user = $user->fresh();

        $mine = $this->overdue('2027-03-03', ['name' => 'Mine', 'holder_id' => $member->id]);
        $theirs = $this->overdue('2027-03-03', ['name' => 'Theirs']);

        $this->block($user)->assertSee('Mine')->assertDontSee('Theirs')->call('pay', $theirs->id)->assertForbidden();
        $this->block($user)->call('pay', $mine->id)->assertHasNoErrors();

        $this->assertSame(PaymentStatus::Paid, $mine->fresh()->status);
        $this->assertSame(PaymentStatus::Due, $theirs->fresh()->status);
    }

    public function test_a_payment_of_another_household_cannot_be_answered_here(): void
    {
        $elsewhere = Household::factory()->create(['tracking_mode' => 'recorded']);
        $payment = Payment::factory()->create(['subscription_id' => $this->subscription(['holder_id' => $elsewhere->members()->create(['name' => 'Someone'])->id], $elsewhere)->id, 'due_on' => '2027-03-03']);

        $this->block()->call('pay', $payment->id)->assertNotFound();
        $this->assertSame(PaymentStatus::Due, $payment->fresh()->status);
    }

    public function test_it_reads_the_households_own_day(): void
    {
        $this->overdue('2027-03-10');

        // 23:30 UTC on 10 March is already 11 March in Amsterdam, where a payment due on the 10th is now overdue.
        $this->travelTo('2027-03-10 23:30:00');

        $this->assertCount(1, app(NeedsAction::class)->forUser($this->owner, $this->household->fresh()));
    }
}
