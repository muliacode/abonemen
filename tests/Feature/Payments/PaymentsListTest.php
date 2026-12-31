<?php

namespace Tests\Feature\Payments;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PaymentStatus;
use App\Enums\PermissionScope;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The "To confirm" view of a Household and the Payments list on a Subscription: one tap to Mark as paid, Skip, a way to type
 * the amount, and who may do it.
 */
class PaymentsListTest extends TestCase
{
    use BuildsPayments, BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-04-12 12:00:00');
        $this->household->update(['tracking_mode' => 'recorded', 'recorded_since' => '2027-03-01']);
    }

    private function due(string $day, array $subscription = [], array $payment = []): Payment
    {
        return Payment::factory()->create(['subscription_id' => $this->subscription(['price_minor' => 999, ...$subscription])->id, 'due_on' => $day, ...$payment]);
    }

    private function toConfirm(?User $user = null)
    {
        return Livewire::actingAs($user ?? $this->owner)->test('payments-list', ['household' => $this->household]);
    }

    public function test_to_confirm_lists_the_due_payments_oldest_first_and_overdue_ones_say_so(): void
    {
        $this->due('2027-04-12', ['name' => 'Today']);
        $this->due('2027-04-01', ['name' => 'Old']);
        $this->due('2027-04-05', ['name' => 'Paid one'], ['status' => PaymentStatus::Paid, 'amount_minor' => 500, 'currency' => 'EUR']);
        $this->due('2027-04-06', ['name' => 'Skipped one'], ['status' => PaymentStatus::Skipped]);

        $page = $this->toConfirm();

        $page->assertSeeInOrder(['Old', 'Today'])
            ->assertDontSee('Paid one')
            ->assertDontSee('Skipped one')
            ->assertSee('Overdue')
            ->assertSee('9.99 EUR', false);

        $this->assertCount(2, $page->instance()->rows);
        $this->assertTrue($page->instance()->rows[0]['overdue']);
        $this->assertFalse($page->instance()->rows[1]['overdue'], 'A payment due today is due, not overdue.');
    }

    public function test_to_confirm_says_so_when_there_is_nothing_to_confirm(): void
    {
        $this->toConfirm()->assertSee('Nothing to confirm');
    }

    public function test_mark_as_paid_is_one_tap_with_the_expected_amount(): void
    {
        $payment = $this->due('2027-04-10');

        $this->toConfirm()->call('pay', $payment->id)->assertHasNoErrors()->assertSee('Marked as paid.');

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertSame(999, $payment->amount_minor);
    }

    public function test_a_different_amount_can_be_typed_in_a_dialog_that_starts_with_the_expected_one(): void
    {
        $payment = $this->due('2027-04-10');

        $this->toConfirm()
            ->call('edit', $payment->id)
            ->assertSet('amount', '9.99')
            ->set('amount', '10,89')
            ->call('savePaid')
            ->assertHasNoErrors();

        $this->assertSame(1089, $payment->fresh()->amount_minor);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_a_bad_amount_is_refused_and_nothing_changes(): void
    {
        $payment = $this->due('2027-04-10');

        $this->toConfirm()
            ->call('edit', $payment->id)
            ->set('amount', 'ten euros')
            ->call('savePaid')
            ->assertHasErrors('amount');

        $this->assertSame(PaymentStatus::Due, $payment->fresh()->status);
    }

    public function test_skip_and_undo(): void
    {
        $payment = $this->due('2027-04-10');
        $page = $this->toConfirm();

        $page->call('skip', $payment->id)->assertSee('Skipped.');
        $this->assertSame(PaymentStatus::Skipped, $payment->fresh()->status);

        $page->call('reopen', $payment->id)->assertSee('Back to due.');
        $this->assertSame(PaymentStatus::Due, $payment->fresh()->status);
    }

    public function test_something_changed_in_the_meantime_is_explained_not_a_crash(): void
    {
        $payment = $this->due('2027-04-10');
        $page = $this->toConfirm();
        $payment->update(['status' => PaymentStatus::Skipped]);

        $page->call('pay', $payment->id)->assertHasErrors('payments');

        $this->assertSame(PaymentStatus::Skipped, $payment->fresh()->status);
    }

    public function test_the_subscription_page_lists_all_its_payments_newest_first(): void
    {
        $payment = $this->due('2027-03-10', ['name' => 'Netflix'], ['status' => PaymentStatus::Paid, 'amount_minor' => 1100, 'currency' => 'EUR']);
        Payment::factory()->create(['subscription_id' => $payment->subscription_id, 'due_on' => '2027-04-10']);
        $this->due('2027-04-10', ['name' => 'Other']);

        $page = Livewire::actingAs($this->owner)->test('payments-list', ['household' => $this->household, 'subscription' => $payment->subscription_id]);

        $this->assertSame(['2027-04-10', '2027-03-10'], $page->instance()->rows->map(fn ($row) => $row['id'])->map(fn ($id) => Payment::find($id)->due_on->format('Y-m-d'))->all());
        $page->assertSee('11.00 EUR', false)->assertDontSee('Other');
    }

    public function test_the_subscription_page_shows_payments_in_recorded_mode_and_when_some_are_left_from_before(): void
    {
        $payment = $this->due('2027-04-10');
        $url = route('subscriptions.show', [$this->household, $payment->subscription_id]);

        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('data-test="payments-list"', false);

        // Back to Projected: the stored payments are still there to read.
        $this->household->update(['tracking_mode' => 'projected']);
        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('data-test="payments-list"', false);

        // A Household that never recorded has no Payments section at all.
        $other = $this->subscription();
        $this->actingAs($this->owner)->get(route('subscriptions.show', [$this->household, $other->id]))->assertOk()->assertDontSee('data-test="payments-list"', false);
    }

    public function test_the_to_confirm_page_and_its_menu_link_exist_for_a_recorded_household(): void
    {
        $this->due('2027-04-10', ['name' => 'Netflix']);

        $this->actingAs($this->owner)->get(route('payments.index', $this->household))
            ->assertOk()
            ->assertSee('Netflix')
            ->assertSee('data-test="payments-link"', false);
    }

    public function test_a_household_that_never_recorded_has_no_menu_link(): void
    {
        $this->household->update(['tracking_mode' => 'projected']);

        $this->actingAs($this->owner)->get(route('dashboard', $this->household))->assertDontSee('data-test="payments-link"', false);
    }

    public function test_an_editor_confirms_and_a_viewer_only_reads(): void
    {
        $payment = $this->due('2027-04-10', ['name' => 'Netflix']);
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $editor = $this->userWith(HouseholdRole::Editor);

        $this->toConfirm($viewer)->assertSee('Netflix')->assertDontSee('data-test="payment-pay"', false)->assertDontSee('Mark as paid');
        $this->toConfirm($viewer)->call('pay', $payment->id)->assertForbidden();
        $this->toConfirm($viewer)->call('skip', $payment->id)->assertForbidden();
        $this->toConfirm($viewer)->call('edit', $payment->id)->assertForbidden();
        $this->assertSame(PaymentStatus::Due, $payment->fresh()->status);

        $this->toConfirm($editor)->assertSee('data-test="payment-pay"', false)->call('pay', $payment->id)->assertHasNoErrors();
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_a_holder_with_own_scope_confirms_only_the_payments_of_what_they_hold(): void
    {
        $user = User::factory()->create();
        $member = $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'contributor', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo([
            Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Visible), 'web'),
            Permission::findOrCreate(HouseholdPermission::WriteData->named(PermissionScope::Own), 'web'),
        ]);
        $user->assignHouseholdRole($this->household, 'contributor');
        $user = $user->fresh();

        $mine = $this->due('2027-04-10', ['holder_id' => $member->id]);
        $theirs = $this->due('2027-04-10');

        $this->toConfirm($user)->call('pay', $mine->id)->assertHasNoErrors();
        $this->toConfirm($user)->call('pay', $theirs->id)->assertForbidden();

        $this->assertSame(PaymentStatus::Paid, $mine->fresh()->status);
        $this->assertSame(PaymentStatus::Due, $theirs->fresh()->status);
    }

    public function test_a_role_that_reads_only_its_own_subscriptions_sees_only_their_payments(): void
    {
        $user = User::factory()->create();
        $member = $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'self-only', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo(Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Own), 'web'));
        $user->assignHouseholdRole($this->household, 'self-only');

        $this->due('2027-04-10', ['holder_id' => $member->id, 'name' => 'Mine']);
        $this->due('2027-04-10', ['name' => 'Secret']);

        $this->toConfirm($user->fresh())->assertSee('Mine')->assertDontSee('Secret');
    }

    public function test_another_households_payment_cannot_be_reached(): void
    {
        $other = Household::factory()->create();
        $foreign = Payment::factory()->create(['subscription_id' => Subscription::factory()->create(['household_id' => $other->id])->id]);

        $this->toConfirm()->call('pay', $foreign->id)->assertNotFound();

        $this->assertSame(PaymentStatus::Due, $foreign->fresh()->status);
    }

    public function test_a_stranger_cannot_open_the_page(): void
    {
        $stranger = User::factory()->withHousehold()->create();

        $this->actingAs($stranger)->get(route('payments.index', $this->household))->assertForbidden();
    }
}
