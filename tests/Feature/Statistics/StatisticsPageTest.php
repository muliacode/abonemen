<?php

namespace Tests\Feature\Statistics;

use App\Enums\DateFormat;
use App\Enums\HouseholdRole;
use App\Enums\NumberFormat;
use App\Enums\TrackingMode;
use App\Enums\Visibility;
use App\Models\ExchangeRate;
use App\Models\Payment;
use App\Models\User;
use App\Support\PlatformSettings;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsStatistics;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * What the Statistics page says and draws: every figure in a table, the charts as a picture of the same numbers, the words that
 * tell what the figures are made of, and only what the person may see.
 */
class StatisticsPageTest extends TestCase
{
    use BuildsStatistics, BuildsSubscriptions, BuildsVisibility, FakesFrankfurter, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->today();
        $this->nothingMayBeRequested();
        $this->makeEveryone();
    }

    private function page(?User $as = null, array $query = []): Testable
    {
        return Livewire::withQueryParams($query)->actingAs($as ?? $this->owner)->test('pages::statistics', ['current_household' => $this->household->fresh()]);
    }

    private function html(?User $as = null, string $query = ''): DOMXPath
    {
        $response = $this->actingAs($as ?? $this->owner)->get(route('statistics', $this->household->fresh()).$query)->assertOk();

        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    private function ratesAreOn(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-06-04', 'rate' => '1.25']);
    }

    public function test_a_guest_is_sent_to_sign_in_and_a_stranger_is_refused(): void
    {
        $this->get(route('statistics', $this->household))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('statistics', $this->household))->assertForbidden();
        $this->actingAs(User::factory()->instanceAdmin()->create())->get(route('statistics', $this->household))->assertForbidden();
    }

    public function test_the_page_says_what_it_is_based_on(): void
    {
        $this->monthly();

        $this->page()->assertSee('Statistics')->assertSee('Based on the subscriptions you can see.')->assertSeeHtml('data-test="statistics-scope"');
        $this->page($this->userWith(HouseholdRole::Viewer))->assertSee('Based on the subscriptions you can see.');
    }

    public function test_an_empty_household_says_so_and_no_chart_is_drawn(): void
    {
        $this->page()->assertSeeHtml('data-test="statistics-empty"')->assertSee('Once you add a Subscription, this page shows where the money goes.')->assertDontSeeHtml('<svg');
        $this->page($this->userWith(HouseholdRole::Viewer))->assertSee('There is nothing here that you can see yet.');
    }

    public function test_a_household_with_subscriptions_but_no_payment_in_the_months_says_so(): void
    {
        $this->monthly(['status' => 'ended', 'ends_on' => '2024-01-01']);

        $this->page()->assertSeeHtml('data-test="statistics-no-costs"')->assertSee('No payments fall in these 24 months.');
    }

    public function test_every_figure_is_in_a_table_and_the_chart_is_only_a_picture_of_it(): void
    {
        $this->monthly(['price_minor' => 12_50]);

        $page = $this->html();

        // One row per month in the trend table, and one per group in each breakdown, all server-rendered.
        $this->assertSame(24, $page->query('//table[@data-test="statistics-trend-table"]/tbody/tr')->length);
        $this->assertSame(3, $page->query('//*[@data-test="statistics-breakdown"]//table')->length);
        $this->assertSame(1, $page->query('//*[@data-dimension="category"]//tbody/tr')->length);
        $this->assertStringContainsString('12.50 EUR', $page->query('//tr[@data-month="2026-06"]')->item(0)->textContent);

        // Every table has a caption or a name, and column and row headers.
        foreach ($page->query('//table') as $table) {
            $named = $page->query('caption', $table)->length > 0 || $table->hasAttribute('aria-labelledby');
            $this->assertTrue($named, 'A table is named.');
            $this->assertGreaterThan(0, $page->query('thead//th[@scope="col"]', $table)->length);
            $this->assertGreaterThan(0, $page->query('tbody//th[@scope="row"]', $table)->length);
        }
    }

    public function test_the_chart_is_a_named_picture_with_the_scale_and_the_two_halves_in_words(): void
    {
        $this->monthly();

        $page = $this->html();
        $chart = $page->query('//svg[@role="img"]')->item(0);

        $this->assertNotNull($chart);
        foreach (explode(' ', $chart->getAttribute('aria-labelledby')) as $id) {
            $this->assertNotSame('', trim($page->query('//*[@id="'.$id.'"]')->item(0)->textContent), "The chart is named by #{$id}.");
        }
        $this->assertStringContainsString('The same figures are in the table below.', $page->query('//*[@id="trend-desc"]')->item(0)->textContent);

        $text = $page->query('.', $chart)->item(0)->textContent;
        $this->assertStringContainsString('Cost per month, in EUR', $text);
        $this->assertStringContainsString('Last 12 months', $text);
        $this->assertStringContainsString('Next 12 months', $text);

        // The months ahead are drawn with a pattern, not with another colour, and the legend says so.
        $this->assertGreaterThan(0, $page->query('.//rect[contains(@fill, "url(#trend-hatch)")]', $chart)->length);
        $this->assertGreaterThan(0, $page->query('.//pattern[@id="trend-hatch"]', $chart)->length);
        $this->assertStringContainsString('hatched columns the next 12', $page->query('//figcaption')->item(0)->textContent);

        // The scrolling region is reachable by keyboard and named.
        $region = $page->query('//*[@role="region"][@tabindex="0"]')->item(0);
        $this->assertNotSame('', $region->getAttribute('aria-label'));
    }

    public function test_the_small_bars_beside_the_shares_are_hidden_from_assistive_technology(): void
    {
        $this->monthly();

        foreach ($this->html()->query('//*[@data-test="statistics-breakdown"]//svg') as $bar) {
            $this->assertSame('true', $bar->getAttribute('aria-hidden'));
        }
    }

    public function test_the_charts_need_no_script(): void
    {
        $this->monthly();

        $response = $this->actingAs($this->owner)->get(route('statistics', $this->household->fresh()))->assertOk();

        // Drawn on the server: the numbers are in the markup, none of it waits for a script or a chart library.
        $response->assertSee('<svg', false)->assertDontSee('chart.js', false)->assertDontSee('apexcharts', false);
    }

    public function test_a_projected_household_is_told_everything_is_calculated_and_has_no_based_on_column(): void
    {
        $this->monthly();

        $page = $this->page();

        $page->assertSee('All figures are calculated from prices and cycles.')->assertDontSee('Recorded and calculated');
        $this->assertSame(0, $this->html()->query('//th[normalize-space()="Based on"]')->length);
    }

    public function test_months_that_mix_recorded_and_calculated_payments_are_labelled_in_words_and_in_the_table(): void
    {
        $subscription = $this->monthly();
        $this->household->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => '2026-05-20']);
        Payment::factory()->paid(11_50)->create(['subscription_id' => $subscription->id, 'due_on' => '2026-06-05']);

        $page = $this->page();

        $page->assertSee('From 20 May 2026 the figures use the payments you confirmed.')
            ->assertSee('A month with both is marked "Recorded and calculated".')
            ->assertSee('This period mixes recorded and calculated figures.')
            ->assertSeeHtml('data-basis="mixed"');

        $html = $this->html();
        $this->assertSame('mixed', $html->query('//tr[@data-month="2026-06"]')->item(0)->getAttribute('data-basis'));
        $this->assertStringContainsString('Recorded and calculated', $html->query('//tr[@data-month="2026-06"]')->item(0)->textContent);
        $this->assertStringContainsString('Calculated', $html->query('//tr[@data-month="2026-04"]')->item(0)->textContent);
        $this->assertNotSame(0, $html->query('//th[normalize-space()="Based on"]')->length);
        // The chart stars the mixed month and the legend says what the star means.
        $this->assertStringContainsString('A * marks a month that mixes recorded and calculated payments.', $html->query('//figcaption')->item(0)->textContent);
    }

    public function test_the_next_twelve_months_are_told_apart_from_the_last_twelve_in_words(): void
    {
        $this->monthly();

        $html = $this->html();

        $this->assertStringContainsString('this month', $html->query('//tr[@data-month="2026-06"]')->item(0)->textContent);
        $this->assertStringContainsString('expected', $html->query('//tr[@data-month="2026-07"]')->item(0)->textContent);
        $this->assertStringNotContainsString('expected', $html->query('//tr[@data-month="2026-05"]')->item(0)->textContent);
    }

    public function test_the_period_choice_switches_the_breakdowns_between_the_last_and_the_next_twelve_months(): void
    {
        $this->monthly(['price_minor' => 10_00, 'cycle_unit' => 'year', 'cycle_start_date' => '2025-09-10', 'next_payment_date' => '2026-09-10']);
        $this->monthly(['price_minor' => 1_00, 'cycle_start_date' => '2026-02-05']);

        // Last 12 months: the yearly plan was paid once (September 2025) and the monthly one 5 times (February to June is 5).
        $this->page()->assertSee('Cost in the last 12 months: 15.00 EUR, about 1.25 EUR a month.');
        // Next 12 months: the yearly plan once more and the monthly one 12 times.
        $this->page(query: ['period' => 'next'])->assertSee('Expected cost in the next 12 months: 22.00 EUR, about 1.83 EUR a month.');
        // Anything else falls back to the last twelve.
        $this->page(query: ['period' => 'whenever'])->assertSee('Cost in the last 12 months');
    }

    public function test_the_choices_are_plain_links_that_work_without_a_script(): void
    {
        $this->monthly();
        $this->monthly(['currency' => 'USD']);

        $html = $this->html();
        $links = $html->query('//*[@data-test="statistics-views"]//a');

        $this->assertSame(2, $links->length);
        $this->assertStringContainsString('view=USD', $links->item(1)->getAttribute('href'));
        $this->assertSame('true', $html->query('//a[@data-test="statistics-view-EUR"]')->item(0)->getAttribute('aria-current'));
        $this->assertSame('true', $html->query('//a[@data-test="statistics-period-past"]')->item(0)->getAttribute('aria-current'));
        // The current choice is marked with an icon as well, not by colour.
        $this->assertGreaterThan(0, $html->query('//a[@data-test="statistics-view-EUR"]//svg')->length);
    }

    public function test_the_page_shows_each_currency_on_its_own_and_another_view_by_its_address(): void
    {
        $this->monthly(['price_minor' => 10_00]);
        $this->monthly(['price_minor' => 20_00, 'currency' => 'USD']);

        $this->page()->assertSee('10.00 EUR')->assertDontSee('20.00 USD')->assertDontSeeHtml('statistics-converted');
        $this->page(query: ['view' => 'USD'])->assertSee('20.00 USD')->assertDontSee('10.00 EUR');
        // A currency nothing is charged in falls back to the main one.
        $this->page(query: ['view' => 'GBP'])->assertSee('10.00 EUR');
    }

    public function test_the_converted_view_is_offered_only_with_rates_on_and_says_which_rates_it_used(): void
    {
        $this->monthly(['price_minor' => 10_00]);
        $this->monthly(['price_minor' => 10_00, 'currency' => 'USD']);

        $this->page()->assertDontSee('Everything in EUR');

        $this->ratesAreOn();

        $this->page()->assertSee('Everything in EUR');
        $this->page(query: ['view' => 'converted'])
            ->assertSeeHtml('data-test="statistics-converted"')
            ->assertSee('Converted into EUR at the ECB rates of 4 June 2026.')
            // 10 USD at 1.25 is 8 EUR, added to the 10 EUR plan, for the payments from June; before the rate there is none.
            ->assertSee('Not counting USD: no exchange rate')
            ->assertSee('There is no exchange rate for USD on some days');
    }

    public function test_numbers_and_months_are_written_in_the_readers_formats(): void
    {
        $this->monthly(['price_minor' => 1234_50]);
        $this->owner->update(['number_format' => NumberFormat::PointThenComma, 'date_format' => DateFormat::NumericMonthDayYear]);

        $html = $this->html();
        $row = $html->query('//tr[@data-month="2026-06"]')->item(0)->textContent;

        $this->assertStringContainsString('06/2026', $row);
        $this->assertStringContainsString('1.234,50 EUR', $row);
        // The chart's own scale is written the same way.
        $this->assertStringContainsString('2.000', $html->query('//svg[@role="img"]')->item(0)->textContent);
    }

    public function test_the_page_is_written_in_the_users_language(): void
    {
        $this->monthly();
        $this->owner->update(['locale' => 'nl']);

        $this->actingAs($this->owner->fresh())->get(route('statistics', $this->household->fresh()))->assertOk()
            ->assertSee('Statistieken')->assertSee('Gebaseerd op de abonnementen die je kunt zien.')->assertSee('Kosten per maand')->assertSee('juni 2026')->assertSee('10,00 EUR');
    }

    public function test_a_viewer_sees_no_figure_made_of_what_is_hidden_from_them(): void
    {
        $this->monthly(['price_minor' => 3_00, 'visibility' => Visibility::Everyone]);
        $this->monthly(['price_minor' => 977_00, 'visibility' => Visibility::Restricted]);

        $viewer = $this->page($this->people['viewer']);

        $viewer->assertSee('3.00 EUR')->assertDontSee('977.00')->assertDontSee('980.00');
        $this->page()->assertSee('980.00 EUR');

        // Nor through the address.
        $this->actingAs($this->people['viewer'])->get(route('statistics', $this->household->fresh()).'?view=USD&period=next')->assertOk()->assertDontSee('977.00');
    }

    public function test_the_household_menu_links_to_the_page(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard', $this->household->fresh()))->assertSee('data-test="statistics-link"', false);
    }
}
