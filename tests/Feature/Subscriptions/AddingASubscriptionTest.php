<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\CycleUnit;
use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * An Editor adds a Subscription in a few fields: name, price, currency, cycle and next payment date. The rest has a default.
 */
class AddingASubscriptionTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function form(User $as, ?Household $household = null): Testable
    {
        return Livewire::actingAs($as)->test('subscription-form', ['household' => $household ?? $this->household]);
    }

    private function fillRequired(Testable $form): Testable
    {
        return $form
            ->set('name', 'Netflix')
            ->set('price', '15.99')
            ->set('cycleCount', 1)
            ->set('cycleUnit', 'month')
            ->set('nextPaymentDate', now()->addDays(10)->format('Y-m-d'));
    }

    public function test_only_a_name_a_price_a_currency_a_cycle_and_a_next_payment_date_are_needed(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);

        $this->fillRequired($this->form($editor))->call('save')->assertHasNoErrors()->assertRedirect(route('subscriptions.index', $this->household));

        $subscription = Subscription::sole();

        $this->assertSame('Netflix', $subscription->name);
        $this->assertSame(1599, $subscription->price_minor);
        $this->assertSame(CycleUnit::Month, $subscription->cycle_unit);
        $this->assertNull($subscription->notes);
        $this->assertNull($subscription->url);
        $this->assertNull($subscription->payment_method_id);
    }

    public function test_the_holder_defaults_to_the_creators_own_member_the_currency_to_the_households_and_the_category_to_the_fallback(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $this->household->update(['main_currency' => 'USD']);

        $form = $this->form($editor->fresh(), $this->household->fresh());

        $this->assertSame('USD', $form->get('currency'));
        $this->assertSame($this->memberOf($editor)->id, $form->get('holderId'));

        $this->fillRequired($form)->call('save')->assertHasNoErrors();

        $subscription = Subscription::sole();

        $this->assertSame('USD', $subscription->currency);
        $this->assertSame($this->memberOf($editor)->id, $subscription->holder_id);
        $this->assertTrue($subscription->category->is_fallback);
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue($subscription->renews_automatically);
    }

    public function test_every_subscription_has_exactly_one_holder(): void
    {
        $this->fillRequired($this->form($this->owner))->set('holderId', null)->call('save')->assertHasErrors(['holderId']);

        $this->assertSame(0, Subscription::count());
        $this->assertTrue(DB::getSchemaBuilder()->hasColumn('subscriptions', 'holder_id'));
    }

    public function test_the_required_fields_are_named_when_missing(): void
    {
        $this->form($this->owner)->set('cycleCount', '')->call('save')
            ->assertHasErrors(['name', 'price', 'cycleCount', 'nextPaymentDate']);

        $this->assertSame(0, Subscription::count());
    }

    public function test_notes_a_web_address_a_payment_method_and_renewing_by_hand_are_optional(): void
    {
        $method = PaymentMethod::factory()->for($this->household)->create(['name' => 'Visa ending 42']);

        $this->fillRequired($this->form($this->owner))
            ->set('notes', 'Cancel before the 3rd.')
            ->set('url', 'https://example.com/cancel')
            ->set('paymentMethodId', $method->id)
            ->set('renewsAutomatically', false)
            ->call('save')
            ->assertHasNoErrors();

        $subscription = Subscription::sole();

        $this->assertSame('Cancel before the 3rd.', $subscription->notes);
        $this->assertSame('https://example.com/cancel', $subscription->url);
        $this->assertSame($method->id, $subscription->payment_method_id);
        $this->assertFalse($subscription->renews_automatically);
    }

    public function test_a_comma_works_as_a_decimal_point_and_a_currency_keeps_its_own_decimals(): void
    {
        $this->fillRequired($this->form($this->owner))->set('price', '9,99')->call('save')->assertHasNoErrors();
        $this->fillRequired($this->form($this->owner))->set('price', '1500')->set('currency', 'JPY')->call('save')->assertHasNoErrors();

        $this->assertEqualsCanonicalizing([999, 1500], Subscription::all()->pluck('price_minor')->all());
    }

    public function test_a_price_that_is_not_a_plain_amount_is_refused(): void
    {
        foreach (['abc', '-5', '1.234,56', '9.999', '', '1e3'] as $price) {
            $this->fillRequired($this->form($this->owner))->set('price', $price)->call('save')->assertHasErrors(['price']);
        }

        $this->fillRequired($this->form($this->owner))->set('currency', 'JPY')->set('price', '10.5')->call('save')->assertHasErrors(['price']);
        $this->assertSame(0, Subscription::count());
    }

    public function test_a_cycle_can_be_every_n_days_weeks_months_or_years(): void
    {
        foreach (['day' => 10, 'week' => 2, 'month' => 3, 'year' => 1] as $unit => $count) {
            $this->fillRequired($this->form($this->owner))->set('cycleUnit', $unit)->set('cycleCount', $count)->call('save')->assertHasNoErrors();
        }

        $this->assertSame(4, Subscription::count());
        $this->fillRequired($this->form($this->owner))->set('cycleCount', 0)->call('save')->assertHasErrors(['cycleCount']);
        $this->fillRequired($this->form($this->owner))->set('cycleUnit', 'fortnight')->call('save')->assertHasErrors(['cycleUnit']);
    }

    public function test_a_web_address_must_be_http_or_https(): void
    {
        $this->fillRequired($this->form($this->owner))->set('url', 'javascript:alert(1)')->call('save')->assertHasErrors(['url']);
        $this->fillRequired($this->form($this->owner))->set('url', 'not a link')->call('save')->assertHasErrors(['url']);

        $this->assertSame(0, Subscription::count());
    }

    public function test_an_editor_may_choose_another_member_as_the_holder(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $partner = $this->memberOf($this->userWith(HouseholdRole::Viewer));

        $this->fillRequired($this->form($editor))->set('holderId', $partner->id)->call('save')->assertHasNoErrors();

        $this->assertSame($partner->id, Subscription::sole()->holder_id);
    }

    public function test_a_holder_category_or_payment_method_of_another_household_is_refused(): void
    {
        $other = Household::factory()->create();
        $stranger = $this->userWith(HouseholdRole::Owner, $other);
        $strangerCategory = $other->fallbackCategory();
        $strangerMethod = PaymentMethod::factory()->for($other)->create();

        $this->fillRequired($this->form($this->owner))->set('holderId', $this->memberOf($stranger, $other)->id)->call('save')->assertHasErrors(['holderId']);
        $this->fillRequired($this->form($this->owner))->set('categoryId', $strangerCategory->id)->call('save')->assertHasErrors(['categoryId']);
        $this->fillRequired($this->form($this->owner))->set('paymentMethodId', $strangerMethod->id)->call('save')->assertHasErrors(['paymentMethodId']);

        $this->assertSame(0, Subscription::count());
    }

    public function test_a_viewer_cannot_open_the_page_or_save(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);

        $this->actingAs($viewer)->get(route('subscriptions.create', $this->household))->assertForbidden();

        Livewire::actingAs($viewer)->test('subscription-form', ['household' => $this->household])->assertForbidden();

        $this->assertSame(0, Subscription::count());
    }

    public function test_someone_outside_the_household_cannot_add_to_it(): void
    {
        $stranger = $this->userWith(HouseholdRole::Owner, Household::factory()->create());

        $this->actingAs($stranger)->get(route('subscriptions.create', $this->household))->assertForbidden();
    }

    public function test_a_date_already_in_the_past_moves_on_to_the_next_payment(): void
    {
        $this->travelTo('2027-03-10 12:00:00');

        $this->fillRequired($this->form($this->owner))->set('nextPaymentDate', '2027-01-31')->call('save')->assertHasNoErrors();

        $subscription = Subscription::sole();

        $this->assertSame('2027-03-31', $subscription->next_payment_date->toDateString());
        // The cycle still counts from the 31st that was typed.
        $this->assertSame('2027-01-31', $subscription->cycle_start_date->toDateString());
    }

    public function test_a_subscription_that_does_not_renew_automatically_keeps_a_date_in_the_past(): void
    {
        $this->travelTo('2027-03-10 12:00:00');

        $this->fillRequired($this->form($this->owner))->set('nextPaymentDate', '2027-01-31')->set('renewsAutomatically', false)->call('save');

        $this->assertSame('2027-01-31', Subscription::sole()->next_payment_date->toDateString());
    }

    public function test_name_notes_web_address_and_price_are_unreadable_in_the_raw_database(): void
    {
        $this->fillRequired($this->form($this->owner))
            ->set('name', 'Zwembadabonnement')
            ->set('price', '12.34')
            ->set('notes', 'Pincode onder de mat')
            ->set('url', 'https://zwembad.example/opzeggen')
            ->call('save')
            ->assertHasNoErrors();

        $raw = json_encode(DB::table('subscriptions')->get());

        foreach (['Zwembad', 'Pincode', 'zwembad.example'] as $plain) {
            $this->assertStringNotContainsString($plain, $raw);
        }

        $this->assertSame('Zwembadabonnement', Subscription::sole()->name);
        $this->assertSame(1234, Subscription::sole()->price_minor);
    }

    public function test_the_lifecycle_statuses_exist_and_a_new_subscription_is_active(): void
    {
        $this->assertSame(['trial', 'active', 'paused', 'cancelled', 'ended'], array_map(fn ($case) => $case->value, SubscriptionStatus::cases()));

        $this->fillRequired($this->form($this->owner))->call('save');

        $this->assertSame(SubscriptionStatus::Active, Subscription::sole()->status);
    }
}
