<?php

namespace Tests\Feature\Export;

use App\Enums\HouseholdRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The Export page: one sentence, two plain buttons, and for Owners the choice between what they see and the whole Household.
 */
class ExportPageTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function page(User $user)
    {
        return $this->actingAs($user)->get(route('households.export', $this->household));
    }

    public function test_every_member_sees_what_is_included_and_the_two_buttons(): void
    {
        foreach ([HouseholdRole::Owner, HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $this->page($this->userWith($role))
                ->assertOk()
                ->assertSee('Subscriptions, their price history, minimum terms and payments, Categories, Payment methods, Tags and Members of this Household that you can see')
                ->assertSee('Download as spreadsheet (CSV)')
                ->assertSee('Download everything (JSON)')
                ->assertSee('formaction="'.route('households.export.download', [$this->household, 'csv']).'"', false)
                ->assertSee('formaction="'.route('households.export.download', [$this->household, 'json']).'"', false);
        }
    }

    public function test_only_an_owner_is_offered_the_whole_household(): void
    {
        $this->page($this->owner)
            ->assertSee('What to include')
            ->assertSee('What I can see')
            ->assertSee('Whole Household')
            ->assertSee('name="scope" value="visible" checked', false)
            ->assertSee('name="scope" value="household"', false);

        foreach ([HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $this->page($this->userWith($role))
                ->assertDontSee('What to include')
                ->assertDontSee('Whole Household')
                ->assertDontSee('name="scope"', false);
        }
    }

    public function test_the_page_is_for_members_only(): void
    {
        $this->page(User::factory()->create())->assertForbidden();
        $this->page(User::factory()->instanceAdmin()->create())->assertForbidden();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get(route('households.export', $this->household))->assertRedirect(route('login'));
    }

    public function test_the_household_menu_leads_to_it_for_everyone_and_marks_it_when_open(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);

        $this->actingAs($viewer)->get(route('households.edit', $this->household))
            ->assertSee('data-test="household-export-link"', false)
            ->assertSee('href="'.route('households.export', $this->household).'"', false);

        $this->page($viewer)->assertSee('data-test="household-export-link"', false);
    }
}
