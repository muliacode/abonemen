<?php

namespace Tests\Feature\Budgets;

use App\Enums\HouseholdRole;
use App\Models\Budget;
use App\Models\Household;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Concerns\BuildsBudgets;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Who sees and sets Budgets (ADR 0026). Owners and Editors see every Budget and set them; a Member's own User sees that Member's
 * Budget and nobody else's; a Viewer, a Contributor, another Member's User, a non-member and an Instance Admin who is not in the
 * Household see none. Every cell is checked at the policy, the list, the page, the Livewire calls and the export.
 */
class BudgetAccessTest extends TestCase
{
    use BuildsBudgets, BuildsSubscriptions, RefreshDatabase;

    private Budget $whole;

    private Budget $forCategory;

    private Budget $forMember;

    /** @var array<string, User> */
    private array $people;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();

        $this->people = [
            'owner' => $this->owner,
            'editor' => $this->userWith(HouseholdRole::Editor),
            'contributor' => $this->userWith(HouseholdRole::Contributor),
            'viewer' => $this->userWith(HouseholdRole::Viewer),
            // The Viewer whose Member has a Budget, and another Viewer whose Member has none.
            'member viewer' => $member = $this->userWith(HouseholdRole::Viewer),
            'other member' => $this->userWith(HouseholdRole::Viewer),
            'outsider' => User::factory()->create(),
            'instance admin' => User::factory()->instanceAdmin()->create(),
        ];

        $this->whole = $this->budget(100_00);
        $this->forCategory = $this->budget(50_00, $this->category('Streaming'));
        $this->forMember = $this->budget(30_00, $this->memberOf($member));
    }

    /**
     * What each person may see of the three Budgets: whole Household, Category, Member.
     *
     * @return array<string, array{bool, bool, bool}>
     */
    private function expectedView(): array
    {
        return [
            'owner' => [true, true, true],
            'editor' => [true, true, true],
            'contributor' => [false, false, false],
            'viewer' => [false, false, false],
            'member viewer' => [false, false, true],
            'other member' => [false, false, false],
            'outsider' => [false, false, false],
            'instance admin' => [false, false, false],
        ];
    }

    /**
     * @return list<string>
     */
    private function managers(): array
    {
        return ['owner', 'editor'];
    }

    private function livewire(string $who, ?Household $household = null)
    {
        return Livewire::actingAs($this->people[$who])->test('pages::households.budgets', ['household' => $household ?? $this->household]);
    }

    public function test_the_policy_shows_each_budget_to_exactly_the_people_the_rule_names(): void
    {
        foreach ($this->expectedView() as $who => $cells) {
            $gate = Gate::forUser($this->people[$who]);

            foreach ([$this->whole, $this->forCategory, $this->forMember] as $i => $budget) {
                $this->assertSame($cells[$i], $gate->allows('view', $budget), "{$who} viewing budget {$i}");
            }

            $this->assertSame(in_array(true, $cells, true), $gate->allows('viewAny', [Budget::class, $this->household]), "{$who} opening the page");
        }
    }

    public function test_only_owners_and_editors_add_change_and_delete(): void
    {
        foreach (array_keys($this->people) as $who) {
            $gate = Gate::forUser($this->people[$who]);
            $manages = in_array($who, $this->managers(), true);

            $this->assertSame($manages, $gate->allows('create', [Budget::class, $this->household]), "{$who} creating");

            foreach ([$this->whole, $this->forCategory, $this->forMember] as $i => $budget) {
                $this->assertSame($manages, $gate->allows('update', $budget), "{$who} updating budget {$i}");
                $this->assertSame($manages, $gate->allows('delete', $budget), "{$who} deleting budget {$i}");
            }
        }
    }

    public function test_the_list_scope_gives_the_same_answer_as_the_policy(): void
    {
        foreach ($this->people as $who => $user) {
            $listed = Budget::query()->visibleTo($user, $this->household)->pluck('id')->sort()->values()->all();
            $allowed = collect([$this->whole, $this->forCategory, $this->forMember])
                ->filter(fn (Budget $budget) => Gate::forUser($user)->allows('view', $budget))
                ->pluck('id')->sort()->values()->all();

            $this->assertSame($allowed, $listed, "{$who}");
        }
    }

    public function test_a_members_user_does_not_see_a_budget_of_another_household_with_the_same_member_id(): void
    {
        $other = Household::factory()->create();
        $stranger = $this->userWith(HouseholdRole::Viewer, $other);

        // Their Member is in another Household: the Budget set for our Member there is not theirs.
        $this->assertFalse(Gate::forUser($stranger)->allows('view', $this->forMember));
        $this->assertSame([], Budget::query()->visibleTo($stranger, $this->household)->pluck('id')->all());
    }

    public function test_the_page_opens_for_those_who_may_see_something_and_shows_only_that(): void
    {
        foreach ($this->expectedView() as $who => $cells) {
            $response = $this->actingAs($this->people[$who])->get(route('households.budgets', $this->household));

            if (! in_array(true, $cells, true)) {
                $response->assertForbidden();

                continue;
            }

            $response->assertOk();
            $cells[0] ? $response->assertSee('The whole Household: up to') : $response->assertDontSee('The whole Household: up to');
            $cells[1] ? $response->assertSee('Streaming: up to') : $response->assertDontSee('Streaming');
            $cells[2] ? $response->assertSee('Subscriptions held by') : $response->assertDontSee('Subscriptions held by');
        }
    }

    public function test_the_page_lists_exactly_what_the_person_may_see(): void
    {
        foreach ($this->expectedView() as $who => $cells) {
            if (! in_array(true, $cells, true)) {
                $this->livewire($who)->assertForbidden();

                continue;
            }

            $shown = array_map(fn ($figures) => $figures->budget->id, $this->livewire($who)->instance()->figures);
            $expected = collect([$this->whole, $this->forCategory, $this->forMember])->filter(fn (Budget $budget, int $i) => $cells[$i])->pluck('id')->all();

            $this->assertSame($expected, $shown, $who);
        }
    }

    public function test_only_managers_see_the_forms_and_buttons(): void
    {
        foreach (['owner', 'editor'] as $who) {
            $this->livewire($who)->assertSeeHtml('data-test="budget-add-form"')->assertSeeHtml('data-test="budget-edit-button"')->assertSeeHtml('data-test="budget-delete-button"');
        }

        $this->livewire('member viewer')->assertSee('Subscriptions held by')
            ->assertDontSeeHtml('data-test="budget-add-form"')
            ->assertDontSeeHtml('data-test="budget-edit-button"')
            ->assertDontSeeHtml('data-test="budget-delete-button"');
    }

    public function test_the_menu_link_is_only_for_those_who_may_open_the_page(): void
    {
        foreach ($this->expectedView() as $who => $cells) {
            $response = $this->actingAs($this->people[$who])->get(route('households.members', $this->household));

            if (! $this->people[$who]->belongsToHousehold($this->household)) {
                $response->assertForbidden();

                continue;
            }

            in_array(true, $cells, true)
                ? $response->assertSee('data-test="household-budgets-link"', false)
                : $response->assertDontSee('data-test="household-budgets-link"', false);
        }
    }

    public function test_nobody_else_can_act_through_direct_livewire_calls(): void
    {
        foreach (array_keys($this->people) as $who) {
            if (in_array($who, $this->managers(), true)) {
                continue;
            }

            if (! in_array(true, $this->expectedView()[$who], true)) {
                $this->livewire($who)->assertForbidden();

                continue;
            }

            // Only the Member's own User gets this far: the page opens, and every change is refused. A refused call ends the
            // test page, so each call opens its own.
            $this->livewire($who)->set('target', 'household')->set('amount', '5')->call('add')->assertForbidden();

            // A Budget the person may see is refused; one they may not see is not found, so its id says nothing.
            foreach ([$this->whole, $this->forCategory, $this->forMember] as $index => $budget) {
                $seen = $this->expectedView()[$who][$index];

                $this->livewire($who)->call('edit', $budget->id)->assertStatus($seen ? 403 : 404);
                $this->livewire($who)->call('confirmDelete', $budget->id)->assertStatus($seen ? 403 : 404);
            }
        }

        $this->assertSame(3, Budget::count());
        $this->assertSame(100_00, $this->whole->fresh()->amount_minor);
        $this->assertSame(30_00, $this->forMember->fresh()->amount_minor);
    }

    public function test_a_contributor_sees_their_own_members_budget_and_may_not_change_it(): void
    {
        $contributor = $this->userWith(HouseholdRole::Contributor);
        $mine = $this->budget(15_00, $this->memberOf($contributor));

        $this->assertTrue(Gate::forUser($contributor)->allows('view', $mine));
        $this->assertFalse(Gate::forUser($contributor)->allows('view', $this->forMember));
        $this->assertFalse(Gate::forUser($contributor)->allows('update', $mine));
        $this->assertFalse(Gate::forUser($contributor)->allows('delete', $mine));
        $this->assertFalse(Gate::forUser($contributor)->allows('create', [Budget::class, $this->household]));

        $page = Livewire::actingAs($contributor)->test('pages::households.budgets', ['household' => $this->household]);
        $this->assertSame([$mine->id], array_map(fn ($figures) => $figures->budget->id, $page->instance()->figures));

        Livewire::actingAs($contributor)->test('pages::households.budgets', ['household' => $this->household])->call('edit', $mine->id)->assertForbidden();
        Livewire::actingAs($contributor)->test('pages::households.budgets', ['household' => $this->household])->call('edit', $this->forMember->id)->assertStatus(404);
        $this->assertSame(15_00, $mine->fresh()->amount_minor);
    }

    public function test_a_members_user_cannot_change_or_delete_the_budget_they_see_even_by_forging_a_call(): void
    {
        // Nothing is being edited or deleted, so there is nothing to find; and the ids are locked against being set from outside.
        $this->livewire('member viewer')->call('saveEdit')->assertStatus(404);
        $this->livewire('member viewer')->call('delete')->assertStatus(404);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->livewire('member viewer')->set('editingId', $this->whole->id);

        $this->assertSame(30_00, $this->forMember->fresh()->amount_minor);
    }

    public function test_an_owner_cannot_reach_a_budget_of_another_household_by_its_id(): void
    {
        $other = Household::factory()->create();
        $foreign = $this->budget(99_00, household: $other);

        $this->livewire('owner')->call('edit', $foreign->id)->assertStatus(404);
        $this->livewire('owner')->call('confirmDelete', $foreign->id)->assertStatus(404);

        $this->assertSame(99_00, $foreign->fresh()->amount_minor);
        $this->assertSame(4, Budget::count());
    }

    public function test_the_page_of_a_household_is_closed_to_a_member_of_another_household(): void
    {
        $other = Household::factory()->create();
        $owner = $this->userWith(HouseholdRole::Owner, $other);

        $this->actingAs($owner)->get(route('households.budgets', $this->household))->assertForbidden();
        Livewire::actingAs($owner)->test('pages::households.budgets', ['household' => $this->household])->assertForbidden();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get(route('households.budgets', $this->household))->assertRedirect(route('login'));
    }

    public function test_the_dashboard_line_is_shown_to_those_who_may_see_a_budget_and_counts_only_what_they_see(): void
    {
        $this->subscription(['price_minor' => 10_00]);

        // An Owner sees all three Budgets; the Member's own User only theirs.
        foreach ([
            'owner' => 3,
            'editor' => 3,
            'member viewer' => 1,
        ] as $who => $count) {
            $dashboard = Livewire::actingAs($this->people[$who])->test('pages::dashboard', ['current_household' => $this->household]);
            $counts = $dashboard->instance()->budgets;

            $this->assertSame($count, $counts['over'] + $counts['fine'], $who);
        }

        foreach (['contributor', 'viewer', 'other member'] as $who) {
            $dashboard = Livewire::actingAs($this->people[$who])->test('pages::dashboard', ['current_household' => $this->household]);

            $this->assertNull($dashboard->instance()->budgets, $who);
            $dashboard->assertDontSeeHtml('data-test="dashboard-budgets"');
        }
    }

    public function test_the_export_holds_only_the_budgets_the_person_may_see(): void
    {
        foreach ($this->expectedView() as $who => $cells) {
            if (! $this->people[$who]->belongsToHousehold($this->household)) {
                continue;
            }

            $json = $this->actingAs($this->people[$who])->get(route('households.export.download', [$this->household, 'json']))->assertOk()->streamedContent();
            $exported = collect(json_decode($json, true)['budgets'])->pluck('id')->sort()->values()->all();

            $expected = collect([$this->whole, $this->forCategory, $this->forMember])
                ->filter(fn (Budget $budget, int $i) => $cells[$i])->pluck('id')->sort()->values()->all();

            $this->assertSame($expected, $exported, $who);
        }
    }
}
