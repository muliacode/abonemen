<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Everyone in the Household reads the list: search, sort and filters work in memory over protected fields.
 */
class SubscriptionListTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    /**
     * Open the list. The search is typed in, not carried in the address: a search can hold a protected value.
     */
    private function list(?User $as = null, array $query = []): Testable
    {
        $search = $query['q'] ?? null;
        unset($query['q']);

        $list = Livewire::withQueryParams($query)->actingAs($as ?? $this->owner)->test('pages::subscriptions.index', ['current_household' => $this->household]);

        return $search === null ? $list : $list->set('search', $search);
    }

    /**
     * @return list<string>
     */
    private function names(Testable $list): array
    {
        return $list->instance()->rows->pluck('name')->all();
    }

    public function test_an_empty_household_invites_the_first_subscription(): void
    {
        $this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))
            ->assertOk()
            ->assertSee('No Subscriptions yet')
            ->assertSee('data-test="subscription-add-button"', false);

        $this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('subscriptions.index', $this->household))
            ->assertSee('Nothing has been added to this Household yet.')
            ->assertDontSee('data-test="subscription-add-button"', false);
    }

    public function test_the_list_shows_the_amount_with_its_currency_and_cycle_the_next_payment_and_the_holder(): void
    {
        $this->subscription(['name' => 'Netflix', 'price_minor' => 1599, 'currency' => 'EUR', 'next_payment_date' => '2027-03-05']);

        $this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))
            ->assertOk()
            ->assertSee('Netflix')
            ->assertSee('15.99 EUR every month')
            ->assertSee('Next payment: 5 March 2027')
            ->assertSee('Held by '.$this->memberOf($this->owner)->label());
    }

    public function test_dates_follow_the_language(): void
    {
        $this->subscription(['next_payment_date' => '2027-03-05']);
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $viewer->update(['locale' => 'nl']);

        $this->actingAs($viewer->fresh())->get(route('subscriptions.index', $this->household))->assertSee('5 maart 2027');
    }

    public function test_a_subscription_that_is_renewed_by_hand_says_renew_by(): void
    {
        $this->subscription(['name' => 'example.com', 'renews_automatically' => false, 'next_payment_date' => '2027-03-05']);

        $this->actingAs($this->owner)->get(route('subscriptions.index', $this->household))
            ->assertSee('Renew by: 5 March 2027');
    }

    public function test_a_viewer_sees_every_subscription_but_cannot_add_edit_or_delete(): void
    {
        $this->subscription(['name' => 'Netflix']);
        $this->subscription(['name' => 'Spotify']);

        $this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('subscriptions.index', $this->household))
            ->assertOk()
            ->assertSee('Netflix')
            ->assertSee('Spotify')
            ->assertDontSee('data-test="subscription-add-button"', false);
    }

    public function test_another_households_subscriptions_are_never_listed(): void
    {
        $other = Household::factory()->create();
        $stranger = $this->userWith(HouseholdRole::Owner, $other);
        $this->subscription(['name' => 'Secret', 'holder_id' => $this->memberOf($stranger, $other)->id], $other);
        $this->subscription(['name' => 'Netflix']);

        $this->assertSame(['Netflix'], $this->names($this->list()));
        $this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('subscriptions.index', $other))->assertForbidden();
    }

    public function test_search_finds_a_name_notes_a_web_address_a_holder_a_category_and_a_payment_method_in_any_case(): void
    {
        $method = PaymentMethod::factory()->for($this->household)->create(['name' => 'Visa ending 42']);
        $this->subscription(['name' => 'Netflix', 'notes' => 'Shared with the neighbours']);
        $this->subscription(['name' => 'Spotify', 'url' => 'https://spotify.example/cancel']);
        $this->subscription(['name' => 'Gym', 'payment_method_id' => $method->id]);

        $this->assertSame(['Netflix'], $this->names($this->list(query: ['q' => 'NEIGHBOURS'])));
        $this->assertSame(['Spotify'], $this->names($this->list(query: ['q' => 'spotify.example'])));
        $this->assertSame(['Gym'], $this->names($this->list(query: ['q' => 'visa'])));
        $this->assertSame(['Gym', 'Netflix', 'Spotify'], collect($this->names($this->list(query: ['q' => $this->memberOf($this->owner)->label()])))->sort()->values()->all());
        $this->assertSame([], $this->names($this->list(query: ['q' => 'nothing like this'])));
    }

    public function test_search_works_in_memory_and_never_puts_the_term_into_the_database_query(): void
    {
        $this->subscription(['name' => 'Netflix']);

        \DB::enableQueryLog();
        $this->names($this->list(query: ['q' => 'netflix']));
        $queries = json_encode(\DB::getQueryLog());
        \DB::disableQueryLog();

        $this->assertStringNotContainsString('netflix', strtolower($queries));
    }

    public function test_it_sorts_by_next_payment_name_holder_and_category(): void
    {
        $partner = $this->memberOf($this->userWith(HouseholdRole::Editor));
        $this->subscription(['name' => 'Charlie', 'next_payment_date' => '2027-01-03']);
        $this->subscription(['name' => 'alpha', 'next_payment_date' => '2027-01-20', 'holder_id' => $partner->id]);
        $this->subscription(['name' => 'Bravo', 'next_payment_date' => '2027-01-10']);

        $this->assertSame(['Charlie', 'Bravo', 'alpha'], $this->names($this->list()));
        $this->assertSame(['alpha', 'Bravo', 'Charlie'], $this->names($this->list(query: ['sort' => 'name'])));

        // Held by two Members: sorted by their labels, then by name.
        $labels = fn (array $names) => collect($names)->map(fn ($name) => $name === 'alpha' ? $partner->label() : $this->memberOf($this->owner)->label());
        $byHolder = $this->names($this->list(query: ['sort' => 'holder']));
        $this->assertSame($labels($byHolder)->map(fn ($label) => mb_strtolower($label))->sort()->values()->all(), $labels($byHolder)->map(fn ($label) => mb_strtolower($label))->all());

        $this->assertCount(3, $this->names($this->list(query: ['sort' => 'category'])));
    }

    public function test_it_filters_by_status_category_holder_and_payment_method(): void
    {
        $partner = $this->memberOf($this->userWith(HouseholdRole::Editor));
        $music = $this->household->categories()->create(['name' => 'Music box']);
        $method = PaymentMethod::factory()->for($this->household)->create();

        $this->subscription(['name' => 'Active one']);
        $this->subscription(['name' => 'Paused one', 'status' => SubscriptionStatus::Paused]);
        $this->subscription(['name' => 'Music one', 'category_id' => $music->id]);
        $this->subscription(['name' => 'Partner one', 'holder_id' => $partner->id]);
        $this->subscription(['name' => 'Paid one', 'payment_method_id' => $method->id]);

        $this->assertSame(['Paused one'], $this->names($this->list(query: ['status' => 'paused'])));
        $this->assertSame(['Music one'], $this->names($this->list(query: ['category' => (string) $music->id])));
        $this->assertSame(['Partner one'], $this->names($this->list(query: ['holder' => (string) $partner->id])));
        $this->assertSame(['Paid one'], $this->names($this->list(query: ['paid-with' => (string) $method->id])));
        $this->assertCount(4, $this->names($this->list(query: ['paid-with' => 'none'])));
        $this->assertSame(['Partner one'], $this->names($this->list(query: ['holder' => (string) $partner->id, 'status' => 'active'])));
    }

    public function test_what_is_searched_for_is_not_put_in_the_address(): void
    {
        $this->subscription(['name' => 'Netflix']);

        $html = $this->list(query: ['q' => 'netflix'])->html();

        $this->assertStringNotContainsString('q=netflix', $html);
        $this->assertStringNotContainsString('"as":"q"', $html);
    }

    public function test_clearing_the_search_and_filters_shows_everything_again(): void
    {
        $this->subscription(['name' => 'Netflix']);
        $this->subscription(['name' => 'Spotify']);

        $list = $this->list(query: ['q' => 'netflix']);
        $this->assertSame(['Netflix'], $this->names($list));

        $list->call('clearFilters');
        $this->assertCount(2, $this->names($list));
    }

    public function test_no_match_is_said_in_words(): void
    {
        $this->subscription(['name' => 'Netflix']);

        $this->list(query: ['q' => 'zzz'])->assertSee('No Subscription matches. Try fewer filters.')->assertSee('Clear search and filters');
    }

    public function test_the_household_lands_on_its_subscriptions_and_the_dashboard_is_still_there(): void
    {
        $this->assertSame(route('subscriptions.index', $this->household), $this->owner->homeUrl());

        $html = $this->actingAs($this->owner)->get(route('dashboard', $this->household))->assertOk()->getContent();

        $this->assertStringContainsString('data-test="subscriptions-link"', $html);
        $this->assertStringContainsString(route('subscriptions.index', $this->household), $html);
    }

    public function test_a_hidden_term_in_a_stranger_search_does_not_leak_between_households(): void
    {
        $other = Household::factory()->create();
        $stranger = $this->userWith(HouseholdRole::Owner, $other);
        $this->subscription(['name' => 'Our Netflix']);
        $this->subscription(['name' => 'Their Netflix', 'holder_id' => $this->memberOf($stranger, $other)->id], $other);

        $this->assertSame(['Our Netflix'], $this->names($this->list(query: ['q' => 'netflix'])));
    }
}
