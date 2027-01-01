<?php

namespace Tests\Feature\Visibility;

use App\Enums\HouseholdVisibility;
use App\Enums\Visibility;
use App\Models\User;
use App\Support\HouseholdBudgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsBudgets;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\TestCase;

/**
 * Budgets are seen by whoever reads everything, and by a Member's own User for that Member's Budget (ADR 0026), so a
 * Budget is never made of Subscriptions its reader may not see: a Viewer is not shown a Household or Category figure, and the
 * Member's own User is shown a figure made of what they hold, which they always see.
 */
class BudgetsAndVisibilityTest extends TestCase
{
    use BuildsBudgets, BuildsSubscriptions, BuildsVisibility, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
        $this->householdDefault(HouseholdVisibility::Hidden);
        $this->makeEveryone();
    }

    /**
     * @return list<string>
     */
    private function budgetNames(User $user): array
    {
        return array_map(fn ($figures) => $figures->budget->scope->value, app(HouseholdBudgets::class)->for($user, $this->household, $this->household->today()));
    }

    public function test_the_members_own_user_sees_a_budget_made_of_what_they_hold_even_when_it_is_restricted(): void
    {
        $holder = $this->people['holder'];
        $this->subscription(['price_minor' => 10_00, 'currency' => 'EUR', 'visibility' => Visibility::Restricted, 'holder_id' => $this->memberOf($holder)->id]);
        $this->subscription(['price_minor' => 90_00, 'currency' => 'EUR', 'visibility' => Visibility::Restricted]);
        $this->budget(50_00, $this->memberOf($holder));
        $this->budget(100_00);

        $figures = app(HouseholdBudgets::class)->for($holder, $this->household, $this->household->today());

        $this->assertCount(1, $figures);
        $this->assertSame(10_00, $figures[0]->use->minor, 'Only what the Member holds, not the 90.00 nobody else may see.');
    }

    public function test_a_viewer_and_a_contributor_are_shown_no_household_or_category_figure(): void
    {
        $category = $this->category('Streaming');
        $this->subscription(['price_minor' => 90_00, 'category_id' => $category->id, 'visibility' => Visibility::Restricted]);
        $this->budget(100_00);
        $this->budget(100_00, $category);

        foreach (['viewer', 'contributor', 'guest'] as $who) {
            $this->assertSame([], $this->budgetNames($this->people[$who]), $who);
        }

        $this->assertSame(['household', 'category'], $this->budgetNames($this->people['editor']));
        $this->assertSame(['household', 'category'], $this->budgetNames($this->owner));
    }

    public function test_an_editor_is_shown_a_budget_that_counts_a_restricted_subscription(): void
    {
        $this->subscription(['price_minor' => 90_00, 'currency' => 'EUR', 'visibility' => Visibility::Restricted]);
        $this->budget(100_00);

        $this->assertSame(90_00, app(HouseholdBudgets::class)->for($this->people['editor'], $this->household, $this->household->today())[0]->use->minor);
    }
}
