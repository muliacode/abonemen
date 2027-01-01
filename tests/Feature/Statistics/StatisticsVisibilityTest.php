<?php

namespace Tests\Feature\Statistics;

use App\Enums\HouseholdVisibility;
use App\Enums\StatisticsDimension;
use App\Enums\Visibility;
use App\Models\Category;
use App\Models\Member;
use App\Models\PaymentMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsStatistics;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\TestCase;

/**
 * A hidden Subscription moves no figure for someone who may not see it: not a month, not a share, not a row of a breakdown
 * (ADR 0029).
 */
class StatisticsVisibilityTest extends TestCase
{
    use BuildsStatistics, BuildsSubscriptions, BuildsVisibility, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->today();
        $this->makeEveryone();
    }

    public function test_a_viewer_does_not_count_what_is_restricted_from_them(): void
    {
        $this->monthly(['price_minor' => 10_00, 'visibility' => Visibility::Everyone]);
        $secret = Category::factory()->create(['household_id' => $this->household->id, 'name' => 'Secret things']);
        $hidden = Member::factory()->create(['household_id' => $this->household->id, 'name' => 'Hidden holder', 'nickname' => null]);
        $card = PaymentMethod::factory()->create(['household_id' => $this->household->id, 'name' => 'Secret card']);
        $this->monthly(['price_minor' => 500_00, 'visibility' => Visibility::Restricted, 'category_id' => $secret->id, 'holder_id' => $hidden->id, 'payment_method_id' => $card->id, 'currency' => 'USD']);

        $viewer = $this->figures($this->people['viewer']);
        $owner = $this->figures();

        $this->assertSame(10_00, $this->byMonth($viewer)['2026-06']);
        $this->assertSame(['EUR'], $viewer->currencies);
        $this->assertNotContains('Secret things', array_keys($this->breakdown($viewer, StatisticsDimension::Category)));
        $this->assertNotContains('Hidden holder', array_keys($this->breakdown($viewer, StatisticsDimension::Member)));
        $this->assertNotContains('Secret card', array_keys($this->breakdown($viewer, StatisticsDimension::PaymentMethod)));

        // The Owner sees it all.
        $this->assertSame(['EUR', 'USD'], $owner->currencies);
        $this->assertSame(500_00, $this->byMonth($owner, 'USD')['2026-06']);
        $this->assertContains('Secret things', array_keys($this->breakdown($owner, StatisticsDimension::Category, view: 'USD')));
    }

    public function test_the_same_person_counts_more_once_something_is_shared_with_them(): void
    {
        $restricted = $this->monthly(['price_minor' => 40_00, 'visibility' => Visibility::Restricted]);

        $this->assertSame([], $this->figures($this->people['guest'])->currencies);

        $this->share($restricted, user: $this->people['guest']);

        $this->assertSame(40_00, $this->byMonth($this->figures($this->people['guest']))['2026-06']);
        $this->assertSame([], $this->figures($this->people['viewer'])->currencies);
    }

    public function test_a_contributor_counts_what_they_hold_and_what_visibility_lets_them_read(): void
    {
        $this->monthly(['price_minor' => 1_00, 'visibility' => Visibility::Restricted]);
        $this->monthly(['price_minor' => 2_00, 'visibility' => Visibility::Restricted, 'holder_id' => $this->memberOf($this->people['contributor'])->id]);
        $this->monthly(['price_minor' => 4_00, 'visibility' => Visibility::Everyone]);

        $this->assertSame(6_00, $this->byMonth($this->figures($this->people['contributor']))['2026-06']);
    }

    public function test_a_household_default_of_hidden_hides_the_subscriptions_that_follow_it_from_a_viewer(): void
    {
        $this->monthly(['price_minor' => 8_00, 'visibility' => Visibility::HouseholdDefault]);

        $this->assertSame(8_00, $this->byMonth($this->figures($this->people['viewer']))['2026-06']);

        $this->householdDefault(HouseholdVisibility::Hidden);

        $this->assertSame([], $this->figures($this->people['viewer'])->currencies);
        $this->assertSame(8_00, $this->byMonth($this->figures($this->people['editor']))['2026-06']);
    }

    public function test_a_household_without_anything_a_viewer_may_see_has_no_figures_at_all(): void
    {
        $this->monthly(['visibility' => Visibility::Restricted]);

        $figures = $this->figures($this->people['viewer']);

        $this->assertSame([], $figures->currencies);
        $this->assertNull($figures->defaultView());
        $this->assertFalse($figures->hasCost('EUR'));
    }
}
