<?php

namespace Tests\Feature\Statistics;

use App\Enums\StatisticsDimension;
use App\Enums\StatisticsWindow;
use App\Enums\TrackingMode;
use App\Models\ExchangeRate;
use App\Models\Payment;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsStatistics;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * Currencies: each on its own by default, and converted only when exchange rates are on, at the rate of the day of each payment,
 * with what has no rate named and never guessed (ADR 0023, 0032).
 */
class StatisticsConversionTest extends TestCase
{
    use BuildsStatistics, BuildsSubscriptions, FakesFrankfurter, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->today();
        $this->nothingMayBeRequested();
    }

    private function ratesAreOn(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        // One euro is a dollar on 4 May, and a dollar and a quarter from 4 June.
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-05-04', 'rate' => '1.00']);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-06-04', 'rate' => '1.25']);
    }

    public function test_every_currency_is_kept_on_its_own_and_nothing_is_converted_by_default(): void
    {
        $this->monthly();
        $this->monthly(['currency' => 'USD', 'price_minor' => 20_00]);

        $figures = $this->figures();

        $this->assertSame(['EUR', 'USD'], $figures->currencies);
        $this->assertSame('EUR', $figures->defaultView());
        $this->assertSame(10_00, $this->byMonth($figures, 'EUR')['2026-06']);
        $this->assertSame(20_00, $this->byMonth($figures, 'USD')['2026-06']);
        // Rates are off: there is no converted view to choose, and nothing was converted.
        $this->assertFalse($figures->canConvert());
        $this->assertSame(['EUR', 'USD'], $figures->views());
        $this->assertSame(0, $figures->months()[11]->cost->converted);
    }

    public function test_the_default_view_is_the_first_currency_when_the_main_one_is_not_used(): void
    {
        $this->monthly(['currency' => 'USD']);

        $this->assertSame('USD', $this->figures()->defaultView());
    }

    public function test_a_household_in_one_currency_is_offered_no_conversion_even_with_rates_on(): void
    {
        $this->ratesAreOn();
        $this->monthly();

        $this->assertFalse($this->figures()->canConvert());
        $this->assertSame(['EUR'], $this->figures()->views());
    }

    public function test_each_payment_is_converted_at_the_rate_of_its_own_day(): void
    {
        $this->ratesAreOn();
        $this->monthly(['currency' => 'USD', 'price_minor' => 10_00]);
        $this->monthly(['price_minor' => 3_00]);

        $figures = $this->figures();
        $months = $this->byMonth($figures, 'converted');

        $this->assertTrue($figures->canConvert());
        $this->assertSame(['EUR', 'USD', 'converted'], $figures->views());
        // 5 May: 10 USD at 1.00 is 10 EUR; 5 June: at 1.25 it is 8 EUR. The euros are added as they are.
        $this->assertSame(10_00 + 3_00, $months['2026-05']);
        $this->assertSame(8_00 + 3_00, $months['2026-06']);
        // Still to come, the rate of today (the latest on or before 15 June) is used: 1.25.
        $this->assertSame(8_00 + 3_00, $months['2026-07']);
        $this->assertSame(8_00 + 3_00, $months['2027-06']);
        // The amounts in each currency are untouched.
        $this->assertSame(10_00, $this->byMonth($figures, 'USD')['2026-06']);
    }

    public function test_the_days_of_the_rates_that_were_used_are_kept_to_be_shown(): void
    {
        $this->ratesAreOn();
        $this->monthly(['currency' => 'USD']);

        $figures = $this->figures();

        $this->assertSame('2026-05-04', $figures->rateFrom->format('Y-m-d'));
        $this->assertSame('2026-06-04', $figures->rateTo->format('Y-m-d'));
    }

    public function test_a_payment_with_no_rate_is_left_out_of_the_converted_figure_and_its_currency_is_named(): void
    {
        $this->ratesAreOn();
        $this->monthly(['currency' => 'USD']);
        $this->monthly(['currency' => 'JPY', 'price_minor' => 1500]);
        $this->monthly(['price_minor' => 3_00]);

        $figures = $this->figures();
        $july = collect($figures->months())->first(fn ($month) => $month->first->format('Y-m') === '2026-07');

        // There is no rate for the yen at all, so it is never in the converted figure, and it is named on it.
        $this->assertSame(['JPY'], $july->cost->missing());
        $this->assertSame(8_00 + 3_00, $figures->amount($july->cost, 'converted')->minor);
        // Nor is a dollar from before the oldest rate: named on the month it belongs to.
        $april = collect($figures->months())->first(fn ($month) => $month->first->format('Y-m') === '2026-04');
        $this->assertSame(['JPY', 'USD'], $april->cost->missing());
        $this->assertSame(3_00, $figures->amount($april->cost, 'converted')->minor);
        // Its own currency still shows every yen.
        $this->assertSame(1500, $this->byMonth($figures, 'JPY')['2026-04']);
        $this->assertSame(['JPY', 'USD'], $figures->total()->missing());
    }

    public function test_the_breakdowns_convert_the_same_way(): void
    {
        $this->ratesAreOn();
        $this->monthly(['currency' => 'USD', 'cycle_start_date' => '2026-05-05', 'next_payment_date' => '2026-07-05']);

        $rows = $this->breakdown($this->figures(), StatisticsDimension::Member, StatisticsWindow::Next, 'converted');

        // Twelve months at today's rate: 10 USD is 8 EUR.
        $this->assertSame([$this->memberOf($this->owner)->label() => 12 * 8_00], $rows);
    }

    public function test_a_paid_payment_keeps_the_rate_it_was_confirmed_at(): void
    {
        $this->ratesAreOn();
        $subscription = $this->monthly(['currency' => 'USD']);
        $this->household->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => '2026-05-20']);
        // Confirmed at 0.90: what was frozen wins over the rate of the day, and is still read if rates are later off.
        Payment::factory()->paid(10_00, 'USD')->create(['subscription_id' => $subscription->id, 'due_on' => '2026-06-05', 'rate' => '0.9', 'rate_currency' => 'EUR', 'rate_date' => '2026-06-05']);

        $this->assertSame(9_00, $this->byMonth($this->figures(), 'converted')['2026-06']);
    }

    public function test_a_frozen_rate_into_another_currency_than_the_main_one_is_not_used(): void
    {
        $this->ratesAreOn();
        $subscription = $this->monthly(['currency' => 'USD']);
        $this->household->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => '2026-05-20']);
        Payment::factory()->paid(10_00, 'USD')->create(['subscription_id' => $subscription->id, 'due_on' => '2026-06-05', 'rate' => '0.9', 'rate_currency' => 'GBP', 'rate_date' => '2026-06-05']);

        // The rate of the day, 1.25, converts it instead.
        $this->assertSame(8_00, $this->byMonth($this->figures(), 'converted')['2026-06']);
    }

    public function test_figures_are_made_without_any_request_to_the_network(): void
    {
        $this->ratesAreOn();
        $this->monthly(['currency' => 'USD']);

        $this->figures();

        $this->assertNothingRequested();
    }
}
