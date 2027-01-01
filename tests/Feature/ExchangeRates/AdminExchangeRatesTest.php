<?php

namespace Tests\Feature\ExchangeRates;

use App\Enums\HouseholdRole;
use App\Models\ExchangeRate;
use App\Models\Household;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * Exchange rates on the Instance Admin's connections page (ADR 0023): a platform switch, off until the admin turns it on, with
 * no Owner switch because nothing about a Household is sent.
 */
class AdminExchangeRatesTest extends TestCase
{
    use FakesFrankfurter, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->instanceAdmin()->create());
        $this->travelTo('2026-01-30 20:00:00');
    }

    public function test_the_connections_page_lists_exchange_rates_as_off_and_says_what_is_sent(): void
    {
        $this->nothingMayBeRequested();

        Livewire::test('pages::admin.connections')
            ->assertSee('Exchange rates')
            ->assertSeeHtml('data-test="rates-state"')
            ->assertSet('ratesOn', false)
            ->assertSee('carries no Household data')
            ->assertDontSeeHtml('data-test="rates-latest"');

        $this->assertNothingRequested();
    }

    public function test_turning_them_on_fetches_the_rates_at_once(): void
    {
        $this->frankfurterAnswers($this->ecbAnswer());

        Livewire::test('pages::admin.connections')
            ->call('turnRatesOn')
            ->assertSet('ratesOn', true)
            ->assertSet('ratesDate', '30 January 2026')
            ->assertSet('ratesStale', false)
            ->assertSee('Newest rate: 30 January 2026');

        $this->assertTrue(app(PlatformSettings::class)->exchangeRatesAreOn());
        $this->assertSame(6, ExchangeRate::count());
    }

    public function test_when_the_service_cannot_be_reached_they_stay_on_and_the_admin_is_told(): void
    {
        $this->frankfurterAnswers(['message' => 'slow down'], 429);

        Livewire::test('pages::admin.connections')
            ->call('turnRatesOn')
            ->assertSet('ratesOn', true)
            ->assertSet('ratesStale', true)
            ->assertSee('No rates have arrived yet.')
            ->assertSee('the rates could not be fetched just now')
            ->assertSeeHtml('role="alert"')
            ->assertSeeHtml('data-test="rates-warning"')
            ->assertSet('ratesStatus', null)
            ->assertOk();

        $this->assertTrue(app(PlatformSettings::class)->exchangeRatesAreOn());
    }

    public function test_rates_that_stopped_arriving_are_flagged(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-16', 'rate' => '1.2500']);

        Livewire::test('pages::admin.connections')
            ->assertSet('ratesStale', true)
            ->assertSeeHtml('data-test="rates-stale"');
    }

    public function test_turning_them_off_stops_all_requests(): void
    {
        $this->frankfurterAnswers($this->ecbAnswer());

        Livewire::test('pages::admin.connections')
            ->call('turnRatesOn')
            ->call('turnRatesOff')
            ->assertSet('ratesOn', false);

        $sent = count(Http::recorded());
        $this->artisan('exchange-rates:fetch')->assertSuccessful();

        $this->assertCount($sent, Http::recorded());
        $this->assertFalse(app(PlatformSettings::class)->exchangeRatesAreOn());
    }

    public function test_only_an_instance_admin_reaches_the_switch(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('instance.connections'))->assertNotFound();
    }

    public function test_an_owner_has_no_switch_for_it_because_nothing_about_the_household_is_sent(): void
    {
        $owner = User::factory()->create();
        $household = Household::factory()->withUser($owner, HouseholdRole::Owner)->create();

        $this->actingAs($owner)->get(route('households.connections', $household))
            ->assertOk()
            ->assertDontSee('Exchange rates');
    }
}
