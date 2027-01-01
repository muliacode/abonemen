<?php

namespace Tests\Feature\Budgets;

use App\Enums\HouseholdRole;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Support\HouseholdBudgets;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsBudgets;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * What the Budgets page and the dashboard line say: each Budget as a sentence with a bar and the same words under it, "over budget"
 * in words, what is not counted, and nothing at all for a Household without Budgets.
 */
class BudgetsPageTest extends TestCase
{
    use BuildsBudgets, BuildsSubscriptions, FakesFrankfurter, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        // Friday 30 January 2026: the day of the newest rate.
        $this->travelTo('2026-01-30 10:00:00');
        $this->nothingMayBeRequested();
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->owner)->test('pages::households.budgets', ['household' => $this->household]);
    }

    private function dashboard(?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::dashboard', ['current_household' => $this->household]);
    }

    private function add(int $minor, array $attributes = []): void
    {
        $this->subscription(['price_minor' => $minor, 'cycle_start_date' => '2026-01-10', 'next_payment_date' => '2026-02-10', ...$attributes]);
    }

    private function ratesAreOn(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-30', 'rate' => '1.25']);
    }

    public function test_a_budget_is_a_sentence_with_a_bar_and_the_same_in_words(): void
    {
        $streaming = $this->category('Streaming');
        $this->budget(100_00, $streaming);
        $this->add(84_00, ['category_id' => $streaming->id]);

        $this->page()
            ->assertSee('Streaming: up to 100.00 EUR a month')
            ->assertSee('84.00 EUR of 100.00 EUR, 84%')
            ->assertSee('16.00 EUR left')
            ->assertSeeHtml('role="progressbar"')
            ->assertSeeHtml('aria-valuenow="84"')
            ->assertSeeHtml('aria-valuetext="84.00 EUR of 100.00 EUR, 84%"')
            ->assertSeeHtml('data-over="no"')
            ->assertDontSee('Over budget');
    }

    public function test_over_budget_is_said_in_words_with_an_icon_not_by_colour_alone(): void
    {
        $this->budget(100_00);
        $this->add(112_00);

        $page = $this->page()
            ->assertSee('112.00 EUR of 100.00 EUR, 112%')
            ->assertSee('Over budget by 12.00 EUR')
            ->assertSeeHtml('data-over="yes"')
            ->assertSeeHtml('aria-valuenow="100"');

        $this->assertStringContainsString('data-test="budget-over"', $page->html());
        // The bar stops at the full width; the words carry how far over.
        $this->assertStringContainsString('width: 100%', $page->html());
    }

    public function test_a_member_budget_reads_as_the_subscriptions_they_hold(): void
    {
        $this->budget(40_00, $this->memberOf($this->owner));

        $this->page()->assertSee('Subscriptions held by '.$this->memberOf($this->owner)->label().': up to 40.00 EUR a month');
    }

    public function test_with_exchange_rates_off_the_screen_says_only_the_main_currency_counts(): void
    {
        $this->budget(100_00);
        $this->add(10_00);
        $this->add(50_00, ['currency' => 'USD']);

        $this->page()
            ->assertSee('Only subscriptions in EUR are counted. Turn on exchange rates to include others.')
            ->assertSee('10.00 EUR of 100.00 EUR, 10%')
            ->assertDontSee('Not counted:');
    }

    public function test_with_exchange_rates_on_other_currencies_count_and_the_rate_day_is_stated(): void
    {
        $this->ratesAreOn();
        $this->budget(100_00);
        $this->add(10_00);
        $this->add(50_00, ['currency' => 'USD']);

        $this->page()
            ->assertDontSee('Only subscriptions in EUR are counted')
            ->assertSee('50.00 EUR of 100.00 EUR, 50%')
            ->assertSee('Other currencies are converted at ECB rates of 30 January');
    }

    public function test_with_rates_on_but_none_for_a_currency_it_is_named_as_not_counted(): void
    {
        $this->ratesAreOn();
        $this->budget(100_00);
        $this->add(10_00);
        $this->add(500_00, ['currency' => 'JPY']);

        $this->page()
            ->assertSee('10.00 EUR of 100.00 EUR, 10%')
            ->assertSee('Not counted: there is no exchange rate for JPY.');
    }

    public function test_the_household_menu_links_to_the_budgets_page_for_an_owner(): void
    {
        $this->actingAs($this->owner)->get(route('households.members', $this->household))->assertSee('data-test="household-budgets-link"', false);
        $this->actingAs($this->owner)->get(route('households.budgets', $this->household))->assertOk()->assertSee('aria-current="page"', false);
    }

    public function test_a_household_without_budgets_sees_nothing_on_the_dashboard(): void
    {
        $this->add(10_00);

        $this->dashboard()->assertDontSeeHtml('data-test="dashboard-budgets"')->assertDontSee('Budgets:');
    }

    public function test_the_dashboard_line_counts_over_and_fine_and_links_to_the_page(): void
    {
        $streaming = $this->category('Streaming');
        $gym = $this->category('Gym');
        $this->budget(10_00, $streaming);
        $this->budget(100_00, $gym);
        $this->budget(500_00);
        $this->add(20_00, ['category_id' => $streaming->id]);

        $dashboard = $this->dashboard()->assertSee('Budgets: 1 over, 2 fine');

        $this->assertStringContainsString('href="'.route('households.budgets', $this->household).'"', $dashboard->html());
    }

    public function test_the_dashboard_line_has_its_own_words_when_all_are_fine_or_all_are_over(): void
    {
        $this->budget(500_00);
        $this->add(20_00);
        $this->dashboard()->assertSee('Budgets: 1 fine')->assertDontSee('1 over');

        $this->household->budgets()->delete();
        $this->budget(5_00);
        $this->dashboard()->assertSee('Budgets: 1 over');
    }

    public function test_a_viewer_without_a_budget_sees_nothing_of_it_on_the_dashboard(): void
    {
        $this->budget(5_00);
        $this->add(20_00);

        $this->dashboard($this->userWith(HouseholdRole::Viewer))->assertDontSeeHtml('data-test="dashboard-budgets"');
    }

    public function test_the_words_are_in_the_users_language(): void
    {
        $this->budget(100_00);
        $this->add(112_00);
        $this->owner->update(['locale' => 'nl']);

        $this->actingAs($this->owner->fresh())->get(route('households.budgets', $this->household))
            ->assertOk()
            ->assertSee('Over budget met 12,00 EUR')
            ->assertSee('Het hele huishouden: tot 100,00 EUR per maand');
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_budgets(): void
    {
        foreach (['Streaming', 'Sport', 'News', 'Music'] as $name) {
            $this->subscription(['price_minor' => 10_00, 'category_id' => $this->category($name)->id]);
        }

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(HouseholdBudgets::class)->for($this->owner, $this->household, CarbonImmutable::today());
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->budget(100_00);
        $one = $count();

        foreach ($this->household->categories()->get() as $category) {
            $this->budget(10_00, $category);
        }
        $this->budget(10_00, $this->memberOf($this->owner));
        $this->assertGreaterThan(4, $this->household->budgets()->count());

        $this->assertSame($one, $count());
    }
}
