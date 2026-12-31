<?php

namespace Tests\Feature\Subscriptions;

use App\Actions\Subscriptions\RecordPriceChange;
use App\Actions\Subscriptions\SaveSubscription;
use App\Actions\Subscriptions\SyncCurrentPrices;
use App\Data\SubscriptionDetails;
use App\Enums\CycleUnit;
use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Subscription;
use App\Models\SubscriptionPrice;
use App\Models\User;
use App\ValueObjects\Cycle;
use App\ValueObjects\Money;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * An Editor records a Price change with the day it starts (even in the future), optionally in another currency. The
 * Subscription keeps its full price history, and the price valid on a date is the one that history gives.
 */
class PriceChangesTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-15 12:00:00');
    }

    private function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    private function change(Subscription $subscription, string $from, string $price, string $currency = 'EUR'): void
    {
        app(RecordPriceChange::class)->handle($subscription, $this->date($from), Money::parse($price, $currency));
    }

    private function priceOn(Subscription $subscription, string $date): string
    {
        $price = $subscription->fresh()->priceOn($this->date($date));

        return $price->minor.' '.$price->currency;
    }

    private function page(Subscription $subscription, User $as): Testable
    {
        return Livewire::actingAs($as)->test('subscription-prices', ['household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function newSubscription(string $price = '9.99', string $start = '2027-01-10'): Subscription
    {
        return app(SaveSubscription::class)->create($this->household, new SubscriptionDetails(
            name: 'Netflix',
            price: Money::parse($price, 'EUR'),
            cycle: new Cycle(1, CycleUnit::Month),
            nextPaymentDate: $this->date($start),
            holderId: $this->memberOf($this->owner)->id,
        ));
    }

    public function test_a_new_subscription_starts_its_history_with_its_price(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $step = $subscription->prices()->sole();

        $this->assertSame('2027-01-10', $step->effective_from->toDateString());
        $this->assertSame(999, $step->price_minor);
        $this->assertSame('EUR', $step->currency);
    }

    public function test_payments_on_or_after_the_change_use_the_new_price_and_earlier_ones_keep_the_old(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->change($subscription, '2027-02-10', '12.99');

        $this->assertSame('999 EUR', $this->priceOn($subscription, '2027-01-10'));
        $this->assertSame('999 EUR', $this->priceOn($subscription, '2027-02-09'));
        $this->assertSame('1299 EUR', $this->priceOn($subscription, '2027-02-10'));
        $this->assertSame('1299 EUR', $this->priceOn($subscription, '2027-03-10'));
    }

    public function test_the_stored_price_follows_a_change_that_is_already_valid(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->change($subscription, '2027-03-15', '12.99');

        $subscription->refresh();

        $this->assertSame(1299, $subscription->price_minor);
        $this->assertSame(1299, $subscription->price()->minor);
    }

    public function test_a_change_dated_in_the_future_leaves_the_stored_price_until_its_day(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->change($subscription, '2027-05-01', '14.99');

        $this->assertSame(999, $subscription->fresh()->price_minor);
        $this->assertSame('1499 EUR', $this->priceOn($subscription, '2027-05-01'));
        $this->assertSame('999 EUR', $this->priceOn($subscription, '2027-04-30'));
    }

    public function test_a_change_may_switch_the_currency(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->change($subscription, '2027-03-01', '10.99', 'USD');

        $this->assertSame('999 EUR', $this->priceOn($subscription, '2027-02-28'));
        $this->assertSame('1099 USD', $this->priceOn($subscription, '2027-03-01'));

        $subscription->refresh();
        $this->assertSame('USD', $subscription->currency);
        $this->assertSame(1099, $subscription->price_minor);
    }

    public function test_several_changes_each_hold_their_own_stretch(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->change($subscription, '2027-09-01', '14.99');
        $this->change($subscription, '2027-02-01', '11.99');
        $this->change($subscription, '2028-01-01', '15.99', 'USD');

        $this->assertSame('999 EUR', $this->priceOn($subscription, '2027-01-31'));
        $this->assertSame('1199 EUR', $this->priceOn($subscription, '2027-08-31'));
        $this->assertSame('1499 EUR', $this->priceOn($subscription, '2027-12-31'));
        $this->assertSame('1599 USD', $this->priceOn($subscription, '2028-01-01'));
        $this->assertSame(4, $subscription->prices()->count());
    }

    public function test_a_second_change_for_the_same_day_replaces_the_first(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->change($subscription, '2027-04-01', '12.99');
        $this->change($subscription, '2027-04-01', '11.49');

        $this->assertSame(2, $subscription->prices()->count());
        $this->assertSame('1149 EUR', $this->priceOn($subscription, '2027-04-01'));
    }

    public function test_a_change_dated_before_the_first_payment_makes_the_earlier_price_the_first(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->change($subscription, '2026-12-01', '7.99');

        $this->assertSame('799 EUR', $this->priceOn($subscription, '2026-11-01'));
        $this->assertSame('799 EUR', $this->priceOn($subscription, '2027-01-09'));
        $this->assertSame('999 EUR', $this->priceOn($subscription, '2027-01-10'));
        $this->assertSame(999, $subscription->fresh()->price_minor);
    }

    public function test_a_subscription_without_any_recorded_step_answers_with_its_stored_price(): void
    {
        $subscription = $this->subscription(['price_minor' => 1500, 'cycle_start_date' => '2027-01-10', 'next_payment_date' => '2027-04-10']);
        $subscription->prices()->delete();

        $this->assertSame('1500 EUR', $this->priceOn($subscription, '2020-01-01'));
        $this->assertSame('1500 EUR', $this->priceOn($subscription, '2030-01-01'));
    }

    public function test_prices_in_the_history_are_stored_protected_and_read_back(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-05-01', '1234.56');

        $raw = DB::table('subscription_prices')->orderBy('id')->pluck('price_minor');

        $this->assertCount(2, $raw);

        foreach ($raw as $stored) {
            $this->assertDoesNotMatchRegularExpression('/^\d+$/', $stored);
            $this->assertStringNotContainsString('123456', $stored);
        }

        $this->assertSame([999, 123456], $subscription->prices()->get()->map->price_minor->all());
    }

    public function test_the_sync_command_applies_a_future_change_on_its_day_in_the_household_time_zone(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-03-16', '12.99', 'USD');

        // 23:30 in Amsterdam on the 15th is still the 15th, even though it is the 16th at 00:30 in no zone that matters here.
        $this->assertSame(0, app(SyncCurrentPrices::class)->handle(new DateTimeImmutable('2027-03-15 22:30:00 UTC')));
        $this->assertSame(999, $subscription->fresh()->price_minor);

        $this->assertSame(1, app(SyncCurrentPrices::class)->handle(new DateTimeImmutable('2027-03-15 23:30:00 UTC')));

        $subscription->refresh();
        $this->assertSame(1299, $subscription->price_minor);
        $this->assertSame('USD', $subscription->currency);
    }

    public function test_the_sync_command_is_idempotent(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-03-16', '12.99');

        $this->travelTo('2027-03-16 12:00:00');

        $this->artisan('subscriptions:sync-prices')->assertSuccessful();
        $this->assertSame(1299, $subscription->fresh()->price_minor);

        $this->assertSame(0, app(SyncCurrentPrices::class)->handle());
        $this->assertSame(1299, $subscription->fresh()->price_minor);
    }

    public function test_the_sync_command_runs_every_hour(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command, 'subscriptions:sync-prices'));

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events->first()->expression);
    }

    public function test_editing_a_subscription_corrects_the_price_valid_today_and_leaves_planned_changes(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-06-01', '14.99');

        Livewire::actingAs($this->owner)
            ->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription->id])
            ->set('price', '10.49')
            ->call('save')
            ->assertHasNoErrors();

        $subscription->refresh();

        $this->assertSame(1049, $subscription->price_minor);
        $this->assertSame(2, $subscription->prices()->count());
        $this->assertSame('1049 EUR', $this->priceOn($subscription, '2027-03-15'));
        $this->assertSame('1499 EUR', $this->priceOn($subscription, '2027-06-01'));
    }

    public function test_the_edit_form_starts_from_the_price_valid_today_even_before_the_stored_copy_caught_up(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        // A change that started today, whose copy on the Subscription has not been brought up to date yet.
        SubscriptionPrice::create([
            'household_id' => $this->household->id,
            'subscription_id' => $subscription->id,
            'effective_from' => '2027-03-15',
            'price_minor' => 1299,
            'currency' => 'USD',
        ]);

        $this->assertSame(999, $subscription->fresh()->price_minor);

        Livewire::actingAs($this->owner)
            ->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription->id])
            ->assertSet('price', '12.99')
            ->assertSet('currency', 'USD')
            ->set('name', 'Netflix Premium')
            ->call('save')
            ->assertHasNoErrors();

        $subscription->refresh();

        $this->assertSame('Netflix Premium', $subscription->name);
        $this->assertSame('1299 USD', $subscription->price_minor.' '.$subscription->currency);
        $this->assertSame(2, $subscription->prices()->count());
    }

    public function test_the_history_lists_every_price_newest_first_and_says_which_is_valid_now(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-02-10', '12.99');
        $this->change($subscription, '2027-06-01', '14.99', 'USD');

        $this->page($subscription, $this->owner)
            ->assertSeeInOrder(['1 June 2027', '14.99 USD', 'Planned', '10 February 2027', '12.99 EUR', 'Valid now', '10 January 2027', 'First price', '9.99 EUR']);
    }

    public function test_an_editor_records_a_price_change_from_the_page(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->page($subscription, $editor)
            ->set('price', '12,99')
            ->set('startsOn', '2027-04-01')
            ->call('record')
            ->assertHasNoErrors()
            ->assertRedirect(route('subscriptions.show', [$this->household, $subscription->id]));

        $this->assertSame('1299 EUR', $this->priceOn($subscription, '2027-04-01'));
        $this->assertSame('999 EUR', $this->priceOn($subscription, '2027-03-31'));
    }

    public function test_the_date_starts_today_and_the_currency_stays_out_of_the_way(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->page($subscription, $this->owner)
            ->assertSet('startsOn', '2027-03-15')
            ->assertSet('changeCurrency', false)
            ->assertSet('currency', 'EUR');
    }

    public function test_the_page_can_switch_the_currency(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->page($subscription, $this->owner)
            ->set('price', '10.99')
            ->set('startsOn', '2027-04-01')
            ->set('changeCurrency', true)
            ->set('currency', 'USD')
            ->call('record')
            ->assertHasNoErrors();

        $this->assertSame('1099 USD', $this->priceOn($subscription, '2027-04-01'));
    }

    public function test_without_choosing_a_currency_the_price_is_in_the_currency_valid_on_that_day(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-06-01', '10.99', 'USD');

        $this->page($subscription, $this->owner)
            ->set('price', '12.99')
            ->set('startsOn', '2027-09-01')
            ->call('record')
            ->assertHasNoErrors();

        $this->assertSame('1299 USD', $this->priceOn($subscription, '2027-09-01'));
    }

    public function test_a_price_and_a_date_are_required_and_must_make_sense(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');

        $this->page($subscription, $this->owner)
            ->set('price', '')
            ->set('startsOn', '')
            ->call('record')
            ->assertHasErrors(['price', 'startsOn']);

        $this->page($subscription, $this->owner)
            ->set('price', 'free')
            ->set('startsOn', '2027-04-01')
            ->call('record')
            ->assertHasErrors(['price']);

        $this->page($subscription, $this->owner)
            ->set('price', '9.999')
            ->set('startsOn', '2027-04-01')
            ->call('record')
            ->assertHasErrors(['price']);

        $this->page($subscription, $this->owner)
            ->set('price', '5')
            ->set('startsOn', 'tomorrow')
            ->call('record')
            ->assertHasErrors(['startsOn']);

        $this->assertSame(1, $subscription->prices()->count());
    }

    public function test_a_viewer_reads_the_history_but_cannot_record_a_change(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-02-10', '12.99');

        $this->page($subscription, $viewer)
            ->assertSee('12.99 EUR')
            ->assertSee('9.99 EUR')
            ->assertDontSee('Price changed')
            ->set('price', '1')
            ->call('record')
            ->assertForbidden();

        $this->assertSame(2, $subscription->prices()->count());
    }

    public function test_a_contributor_changes_the_price_of_what_they_hold_only(): void
    {
        $contributor = $this->userWithOwnScopeRole();
        $own = $this->subscription(['holder_id' => $this->memberOf($contributor)->id]);
        $other = $this->subscription();

        $this->page($own, $contributor)
            ->set('price', '3')
            ->call('record')
            ->assertHasNoErrors();

        $this->page($other, $contributor)
            ->set('price', '3')
            ->call('record')
            ->assertForbidden();

        $this->assertSame(1, $other->prices()->count());
    }

    public function test_someone_outside_the_household_cannot_open_its_history(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $stranger = User::factory()->create();

        Livewire::actingAs($stranger)
            ->test('subscription-prices', ['household' => $this->household, 'subscription' => $subscription->id])
            ->assertForbidden();
    }

    public function test_the_subscription_page_shows_the_price_valid_today_and_the_history(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-03-01', '12.99');

        $this->actingAs($this->owner)
            ->get(route('subscriptions.show', [$this->household, $subscription->id]))
            ->assertOk()
            ->assertSee('data-test="subscription-prices"', false)
            ->assertSee('12.99 EUR')
            ->assertSee('9.99 EUR');
    }

    public function test_a_price_change_belongs_to_one_subscription_of_the_household(): void
    {
        $subscription = $this->newSubscription('9.99', '2027-01-10');
        $this->change($subscription, '2027-03-01', '12.99');

        $step = SubscriptionPrice::query()->latest('id')->first();

        $this->assertSame($this->household->id, $step->household_id);
        $this->assertTrue($step->subscription->is($subscription));
    }

    /**
     * What the Contributor role will be: reads what is visible, changes only what its own Member holds.
     */
    private function userWithOwnScopeRole(): User
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);

        $role = Role::create(['name' => 'contributor', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo([
            Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Visible), 'web'),
            Permission::findOrCreate(HouseholdPermission::WriteData->named(PermissionScope::Own), 'web'),
        ]);
        $user->assignHouseholdRole($this->household, 'contributor');

        return $user->fresh();
    }
}
