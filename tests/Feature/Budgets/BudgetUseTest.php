<?php

namespace Tests\Feature\Budgets;

use App\Data\BudgetFigures;
use App\Enums\CycleUnit;
use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Models\Budget;
use App\Models\ExchangeRate;
use App\Models\Subscription;
use App\Support\HouseholdBudgets;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsBudgets;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\Concerns\FakesFrankfurter;
use Tests\TestCase;

/**
 * How much of a Budget is used: the monthly equivalent of the Active, Cancelled and Trial-converting Subscriptions in its scope,
 * at today's price, in the main currency (ADR 0026).
 */
class BudgetUseTest extends TestCase
{
    use BuildsBudgets, BuildsSubscriptions, BuildsTrials, FakesFrankfurter, RefreshDatabase;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        // Friday 30 January 2026: the day of the newest rate.
        $this->travelTo('2026-01-30 10:00:00');
        $this->today = CarbonImmutable::parse('2026-01-30');
        $this->nothingMayBeRequested();
    }

    private function add(int $minor, array $attributes = []): Subscription
    {
        return $this->subscription(['price_minor' => $minor, 'cycle_start_date' => '2026-01-10', 'next_payment_date' => '2026-02-10', ...$attributes]);
    }

    /**
     * What the owner sees of each Budget, by the order of the Budgets made.
     *
     * @return list<BudgetFigures>
     */
    private function figures(): array
    {
        return app(HouseholdBudgets::class)->for($this->owner, $this->household->fresh(), $this->today);
    }

    private function useOf(Budget $budget): int
    {
        return collect($this->figures())->first(fn (BudgetFigures $figures) => $figures->budget->is($budget))->use->minor;
    }

    private function ratesAreOn(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'USD', 'rate_date' => '2026-01-30', 'rate' => '1.25']);
        ExchangeRate::create(['base' => 'EUR', 'quote' => 'GBP', 'rate_date' => '2026-01-29', 'rate' => '0.80']);
    }

    public function test_active_cancelled_and_converting_trials_count_while_the_others_do_not(): void
    {
        $budget = $this->budget(100_00);

        $this->add(10_00);
        $this->add(20_00, ['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-01-31']);
        $this->add(400_00, ['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-01-30']); // ends today: no longer counts
        $this->add(800_00, ['status' => SubscriptionStatus::Paused, 'resume_on' => '2026-03-01']);
        $this->add(1600_00, ['status' => SubscriptionStatus::Ended, 'ends_on' => '2026-01-01']);
        $this->trial('2026-02-15', attributes: ['price_minor' => 40_00]);
        $this->trial('2026-02-15', converts: false, attributes: ['price_minor' => 3200_00]); // set to just stop: never a cost

        $this->assertSame(10_00 + 20_00 + 40_00, $this->useOf($budget));
    }

    public function test_a_yearly_cost_is_spread_over_twelve_months_like_the_dashboard(): void
    {
        $budget = $this->budget(100_00);

        $this->add(120_00, ['cycle_unit' => CycleUnit::Year]);
        $this->add(5_00, ['cycle_unit' => CycleUnit::Week]);

        $this->assertSame(10_00 + 2167, $this->useOf($budget));
    }

    public function test_the_price_valid_today_is_the_one_that_counts(): void
    {
        $budget = $this->budget(100_00);
        $subscription = $this->add(10_00, ['cycle_start_date' => '2025-06-10']);
        $subscription->prices()->create(['household_id' => $subscription->household_id, 'effective_from' => '2026-01-20', 'price_minor' => 12_00, 'currency' => 'EUR']);
        $subscription->prices()->create(['household_id' => $subscription->household_id, 'effective_from' => '2026-02-01', 'price_minor' => 15_00, 'currency' => 'EUR']);

        $this->assertSame(12_00, $this->useOf($budget));
    }

    public function test_a_category_budget_counts_only_its_category_and_a_member_budget_only_what_they_hold(): void
    {
        $streaming = $this->category('Streaming');
        $gym = $this->category('Gym');
        $anna = $this->memberOf($this->userWith(HouseholdRole::Editor));

        $whole = $this->budget(500_00);
        $forStreaming = $this->budget(50_00, $streaming);
        $forAnna = $this->budget(50_00, $anna);

        $this->add(10_00, ['category_id' => $streaming->id]);
        $this->add(20_00, ['category_id' => $gym->id, 'holder_id' => $anna->id]);
        $this->add(40_00, ['category_id' => $streaming->id, 'holder_id' => $anna->id]);

        $this->assertSame(70_00, $this->useOf($whole));
        $this->assertSame(50_00, $this->useOf($forStreaming));
        $this->assertSame(60_00, $this->useOf($forAnna));
    }

    public function test_it_is_over_only_above_the_amount_and_the_percentage_never_rounds_up_to_a_full_budget(): void
    {
        $budget = $this->budget(100_00);
        $this->add(99_60);

        $figures = $this->figures()[0];
        $this->assertSame(99, $figures->percent);
        $this->assertFalse($figures->isOver());
        $this->assertSame(40, $figures->left()->minor);

        $this->add(40);
        $figures = $this->figures()[0];
        $this->assertSame(100, $figures->percent);
        $this->assertFalse($figures->isOver());
        $this->assertNull($figures->left());
        $this->assertNull($figures->overBy());

        $this->add(12_00);
        $figures = $this->figures()[0];
        $this->assertTrue($figures->isOver());
        $this->assertSame(12_00, $figures->overBy()->minor);
        $this->assertSame(112, $figures->percent);
        $this->assertSame('EUR', $figures->overBy()->currency);
        $this->assertTrue($figures->budget->is($budget));
    }

    public function test_with_exchange_rates_off_only_main_currency_subscriptions_count_and_the_rest_are_named(): void
    {
        $budget = $this->budget(100_00);
        $this->add(10_00);
        $this->add(50_00, ['currency' => 'USD']);

        $figures = $this->figures()[0];

        $this->assertSame(10_00, $figures->use->minor);
        $this->assertSame(['USD'], $figures->uncounted);
        $this->assertNull($figures->rateDate);
        $this->assertTrue($figures->budget->is($budget));
    }

    public function test_with_exchange_rates_on_other_currencies_are_converted_at_the_latest_rate_and_the_day_is_told(): void
    {
        $this->ratesAreOn();
        $this->budget(100_00);
        $this->add(10_00);
        $this->add(50_00, ['currency' => 'USD']); // 50.00 USD at 1.25 USD to the euro = 40.00 EUR
        $this->add(8_00, ['currency' => 'GBP']); // 8.00 GBP at 0.80 GBP to the euro = 10.00 EUR

        $figures = $this->figures()[0];

        $this->assertSame(10_00 + 40_00 + 10_00, $figures->use->minor);
        $this->assertSame([], $figures->uncounted);
        // The oldest day of the rates used.
        $this->assertSame('2026-01-29', $figures->rateDate->format('Y-m-d'));
    }

    public function test_a_currency_with_no_rate_is_left_out_and_named_never_guessed(): void
    {
        $this->ratesAreOn();
        $this->budget(100_00);
        $this->add(10_00);
        $this->add(900_00, ['currency' => 'JPY']);

        $figures = $this->figures()[0];

        $this->assertSame(10_00, $figures->use->minor);
        $this->assertSame(['JPY'], $figures->uncounted);
    }

    public function test_a_budget_with_nothing_in_scope_is_unused(): void
    {
        $empty = $this->budget(100_00, $this->category('Empty'));

        $figures = $this->figures()[0];

        $this->assertTrue($figures->budget->is($empty));
        $this->assertSame(0, $figures->use->minor);
        $this->assertSame(0, $figures->percent);
        $this->assertFalse($figures->isOver());
    }

    public function test_the_whole_household_comes_first_then_categories_and_members_by_name(): void
    {
        $streaming = $this->category('Streaming');
        $apps = $this->category('Apps');
        $member = $this->memberOf($this->owner);

        $this->budget(10_00, $member);
        $this->budget(10_00, $streaming);
        $this->budget(10_00, $apps);
        $this->budget(10_00);

        $scopes = array_map(fn (BudgetFigures $figures) => $figures->budget->scope->value.':'.($figures->budget->category?->name ?? ''), $this->figures());

        $this->assertSame(['household:', 'category:Apps', 'category:Streaming', 'member:'], $scopes);
    }

    public function test_nothing_is_read_for_a_household_without_budgets(): void
    {
        $this->add(10_00);

        $this->assertSame([], $this->figures());
    }
}
