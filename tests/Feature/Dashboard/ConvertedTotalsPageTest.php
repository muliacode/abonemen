<?php

namespace Tests\Feature\Dashboard;

use App\Enums\HouseholdRole;
use App\Models\ExchangeRate;
use App\Models\Subscription;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * With exchange rates on, the dashboard shows one total in the Household's main currency, told with the day of its rates and
 * with the amounts per currency one click away. Anything it cannot convert stays per currency and is named. With rates off
 * it is exactly the per-currency view it always was (ADR 0023).
 */
class ConvertedTotalsPageTest extends TestCase
{
    use BuildsSubscriptions, FakesFrankfurter, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        // Friday 30 January 2026: the day of the newest rate.
        $this->travelTo('2026-01-30 10:00:00');
        $this->nothingMayBeRequested();
    }

    private function dashboard(): Testable
    {
        return Livewire::actingAs($this->owner)->test('pages::dashboard', ['current_household' => $this->household]);
    }

    private function add(string $name, int $minor, string $currency = 'EUR'): Subscription
    {
        return $this->subscription(['name' => $name, 'price_minor' => $minor, 'currency' => $currency, 'cycle_start_date' => '2026-02-10', 'next_payment_date' => '2026-02-10']);
    }

    private function ratesAreOn(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-30', 'rate' => '1.25']);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'GBP', 'rate_date' => '2026-01-29', 'rate' => '0.80']);
    }

    public function test_with_rates_off_the_totals_stay_per_currency_and_nothing_is_converted(): void
    {
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');

        $this->dashboard()
            ->assertSee('Costs in EUR')
            ->assertSee('Costs in USD')
            ->assertSee('About 25.00 USD a month')
            ->assertDontSeeHtml('data-test="dashboard-converted"')
            ->assertDontSeeHtml('data-test="dashboard-breakdown"')
            ->assertDontSee('Converted at');
    }

    public function test_even_with_rates_stored_they_are_not_used_while_off(): void
    {
        $this->ratesAreOn();
        app(PlatformSettings::class)->setExchangeRates(false);
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');

        $this->dashboard()->assertDontSeeHtml('data-test="dashboard-converted"');
    }

    public function test_with_rates_on_one_converted_total_is_shown_with_the_day_of_its_rates(): void
    {
        $this->ratesAreOn();
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');
        $this->add('Club', 1600, 'GBP');

        // 10.00 + 25.00 USD / 1.25 (20.00) + 16.00 GBP / 0.80 (20.00) = 50.00 EUR a month.
        $this->dashboard()
            ->assertSeeHtml('data-test="dashboard-converted"')
            ->assertSee('Everything in EUR')
            ->assertSeeInOrder(['Everything in EUR', 'About 50.00 EUR a month'])
            ->assertSee('Converted at ECB rates of 29 January.');
    }

    public function test_the_amounts_per_currency_are_one_click_away_behind_the_total(): void
    {
        $this->ratesAreOn();
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');

        $page = $this->dashboard()
            ->assertSeeHtml('<details class="mt-5" data-test="dashboard-breakdown">')
            ->assertSee('Show the amounts in each currency')
            ->assertSee('About 10.00 EUR a month')
            ->assertSee('About 25.00 USD a month');

        // Closed until opened: no `open` attribute, and no script needed to open it.
        $this->assertStringNotContainsString('<details open', $page->html());
    }

    public function test_the_rate_is_the_latest_on_or_before_the_households_day_not_a_later_one(): void
    {
        $this->ratesAreOn();
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-31', 'rate' => '2.00']);
        $this->add('Hosting', 2500, 'USD');
        $this->add('Netflix', 1000);

        $this->dashboard()->assertSee('About 30.00 EUR a month');
    }

    public function test_a_currency_without_a_rate_is_named_and_the_figures_stay_per_currency(): void
    {
        $this->ratesAreOn();
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');
        $this->add('Bank', 3000, 'CHF');

        $this->dashboard()
            ->assertSeeHtml('data-test="dashboard-unconverted"')
            ->assertSee('There is no exchange rate for CHF, so the amounts stay in each currency.')
            ->assertDontSeeHtml('data-test="dashboard-converted"')
            ->assertSee('About 30.00 CHF a month')
            ->assertSee('About 25.00 USD a month');
    }

    public function test_when_the_rates_have_stopped_arriving_the_totals_stay_per_currency(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-05', 'rate' => '1.25']);
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');

        $this->dashboard()
            ->assertDontSeeHtml('data-test="dashboard-converted"')
            ->assertSee('There is no exchange rate for USD');
    }

    public function test_a_household_using_only_its_main_currency_sees_no_conversion(): void
    {
        $this->ratesAreOn();
        $this->add('Netflix', 1000);

        $this->dashboard()
            ->assertDontSeeHtml('data-test="dashboard-converted"')
            ->assertDontSeeHtml('data-test="dashboard-unconverted"')
            ->assertSee('About 10.00 EUR a month');
    }

    public function test_changing_the_main_currency_changes_the_totals_and_no_stored_price(): void
    {
        $this->ratesAreOn();
        $netflix = $this->add('Netflix', 1000);
        $hosting = $this->add('Hosting', 2500, 'USD');

        $this->dashboard()->assertSee('About 30.00 EUR a month');

        $this->household->update(['main_currency' => 'USD']);

        $this->dashboard()
            ->assertSee('Everything in USD')
            ->assertSee('About 37.50 USD a month');

        // Only the totals moved: every price and currency is as it was typed.
        $this->assertSame([1000, 'EUR'], [$netflix->fresh()->price_minor, $netflix->fresh()->currency]);
        $this->assertSame([2500, 'USD'], [$hosting->fresh()->price_minor, $hosting->fresh()->currency]);
        $this->assertSame([1000, 'EUR'], [$netflix->fresh()->priceOn(now())->minor, $netflix->fresh()->priceOn(now())->currency]);
    }

    public function test_the_page_never_asks_the_rate_service_for_anything(): void
    {
        $this->ratesAreOn();
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');

        $this->dashboard();
        $this->actingAs($this->owner)->get(route('dashboard', $this->household))->assertOk();

        Http::assertNothingSent();
    }

    public function test_the_converted_total_is_a_plain_page_for_a_viewer_too(): void
    {
        $this->ratesAreOn();
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2500, 'USD');

        $this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('dashboard', $this->household))
            ->assertOk()
            ->assertSee('Converted at ECB rates of 30 January.');
    }
}
