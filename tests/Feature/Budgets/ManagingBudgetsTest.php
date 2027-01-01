<?php

namespace Tests\Feature\Budgets;

use App\Actions\Households\RemoveMember;
use App\Actions\Households\SaveBudget;
use App\Enums\BudgetScope;
use App\Enums\HouseholdRole;
use App\Exceptions\BudgetException;
use App\Models\Budget;
use App\Models\Household;
use App\Models\User;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsBudgets;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * An Owner and an Editor add a Budget in three choices (what it is for, how much, save), change its amount and delete it.
 * There is at most one Budget for the whole Household, for each Category and for each Member.
 */
class ManagingBudgetsTest extends TestCase
{
    use BuildsBudgets, BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function page(?User $as = null, ?Household $household = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::households.budgets', ['household' => $household ?? $this->household]);
    }

    public function test_an_owner_and_an_editor_add_change_and_delete_a_budget(): void
    {
        foreach ([HouseholdRole::Owner, HouseholdRole::Editor] as $role) {
            Budget::query()->delete();

            $page = $this->page($this->userWith($role))
                ->set('target', 'household')
                ->set('amount', '100')
                ->call('add')
                ->assertHasNoErrors()
                ->assertSee('Budget added.')
                ->assertSee('The whole Household: up to 100.00 EUR a month');

            $budget = Budget::sole();
            $this->assertSame(BudgetScope::Household, $budget->scope);
            $this->assertSame(100_00, $budget->amount_minor);

            $page->call('edit', $budget->id)->assertSet('editAmount', '100.00')->set('editAmount', '120,50')->call('saveEdit')->assertHasNoErrors()->assertSee('up to 120.50 EUR a month');
            $this->assertSame(120_50, $budget->fresh()->amount_minor);

            $page->call('confirmDelete', $budget->id)->call('delete')->assertHasNoErrors()->assertSee('Budget deleted.');
            $this->assertSame(0, Budget::count());
        }
    }

    public function test_a_budget_is_added_for_a_category_and_for_a_member_from_the_same_choice(): void
    {
        $streaming = $this->category('Streaming');
        $member = $this->memberOf($this->owner);

        $this->page()->set('target', "category:{$streaming->id}")->set('amount', '50')->call('add')->assertHasNoErrors();
        $this->page()->set('target', "member:{$member->id}")->set('amount', '75.5')->call('add')->assertHasNoErrors();

        $this->assertSame(
            [[BudgetScope::Category, $streaming->id, null, 50_00], [BudgetScope::Member, null, $member->id, 75_50]],
            Budget::orderBy('id')->get()->map(fn (Budget $budget) => [$budget->scope, $budget->category_id, $budget->member_id, $budget->amount_minor])->all(),
        );
    }

    public function test_the_choice_offers_only_what_has_no_budget_yet_and_starts_on_the_first(): void
    {
        $streaming = $this->category('Streaming');
        $gym = $this->category('Gym');

        $page = $this->page();
        $this->assertSame('household', $page->get('target'));
        $choices = $page->instance()->choices;
        $this->assertSame(['household'], array_keys($choices['']));
        $this->assertArrayHasKey("category:{$streaming->id}", $choices['Categories']);
        $this->assertArrayHasKey('member:'.$this->memberOf($this->owner)->id, $choices['Members']);

        $this->budget(10_00);
        $this->budget(10_00, $streaming);
        $this->budget(10_00, $this->memberOf($this->owner));

        $choices = $this->page()->instance()->choices;
        $this->assertArrayNotHasKey('', $choices);
        $this->assertArrayHasKey("category:{$gym->id}", $choices['Categories']);
        $this->assertArrayNotHasKey("category:{$streaming->id}", $choices['Categories']);
        $this->assertArrayNotHasKey('Members', $choices);
    }

    public function test_a_second_budget_for_the_same_thing_is_refused_not_doubled(): void
    {
        $streaming = $this->category('Streaming');
        $this->budget(10_00);
        $this->budget(10_00, $streaming);

        $this->page()->set('target', 'household')->set('amount', '5')->call('add')->assertHasErrors(['target']);
        $this->page()->set('target', "category:{$streaming->id}")->set('amount', '5')->call('add')->assertHasErrors(['target']);

        $this->assertSame(2, Budget::count());
    }

    public function test_the_action_refuses_a_duplicate_and_a_category_or_member_of_another_household(): void
    {
        $save = app(SaveBudget::class);
        $save->create($this->household, BudgetScope::Household, null, Money::ofMinor(10_00, 'EUR'));

        $other = Household::factory()->create();
        $foreign = $this->category('Elsewhere', $other);

        foreach ([
            fn () => $save->create($this->household, BudgetScope::Household, null, Money::ofMinor(5_00, 'EUR')),
            fn () => $save->create($this->household, BudgetScope::Category, $foreign->id, Money::ofMinor(5_00, 'EUR')),
            fn () => $save->create($this->household, BudgetScope::Category, null, Money::ofMinor(5_00, 'EUR')),
            fn () => $save->create($this->household, BudgetScope::Member, 999_999, Money::ofMinor(5_00, 'EUR')),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A Budget that does not belong here was made.');
            } catch (BudgetException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(1, Budget::count());
    }

    public function test_a_choice_from_another_household_is_refused_through_the_page(): void
    {
        $foreign = $this->category('Elsewhere', Household::factory()->create());

        $this->page()->set('target', "category:{$foreign->id}")->set('amount', '5')->call('add')->assertHasErrors(['target']);
        $this->page()->set('target', 'something else')->set('amount', '5')->call('add')->assertHasErrors(['target']);

        $this->assertSame(0, Budget::count());
    }

    public function test_the_amount_is_checked(): void
    {
        foreach (['' => 'required', 'abc' => null, '0' => null, '0.00' => null, '-5' => null, '12.345' => null, '1e3' => null] as $typed => $rule) {
            $this->page()->set('target', 'household')->set('amount', (string) $typed)->call('add')->assertHasErrors(['amount']);
        }

        foreach (['100', '100.5', '99,50', ' 1 000 '] as $typed) {
            Budget::query()->delete();
            $this->page()->set('target', 'household')->set('amount', $typed)->call('add')->assertHasNoErrors();
        }

        $this->assertSame(1000_00, Budget::sole()->amount_minor);
    }

    public function test_the_amount_is_in_the_main_currency_and_follows_its_decimals(): void
    {
        $this->household->update(['main_currency' => 'JPY']);

        $this->page()->set('target', 'household')->set('amount', '1500.5')->call('add')->assertHasErrors(['amount']);
        $this->page()->set('target', 'household')->set('amount', '1500')->call('add')->assertHasNoErrors();

        $this->assertSame(1500, Budget::sole()->amount_minor);
        $this->page()->assertSee('up to 1,500 JPY a month');
    }

    public function test_a_failed_edit_keeps_the_amount(): void
    {
        $budget = $this->budget(10_00);

        $this->page()->call('edit', $budget->id)->set('editAmount', 'nope')->call('saveEdit')->assertHasErrors(['editAmount']);

        $this->assertSame(10_00, $budget->fresh()->amount_minor);
    }

    public function test_deleting_a_category_or_a_member_takes_its_budget_along_and_nothing_else(): void
    {
        $streaming = $this->category('Streaming');
        $this->budget(10_00, $streaming);
        $whole = $this->budget(20_00);

        $streaming->delete();

        $this->assertSame([$whole->id], Budget::pluck('id')->all());
    }

    public function test_removing_a_member_takes_their_budget_and_nobody_elses_with_it(): void
    {
        $leaving = $this->userWith(HouseholdRole::Viewer);
        $staying = $this->userWith(HouseholdRole::Viewer);
        $gone = $this->budget(10_00, $this->memberOf($leaving));
        $kept = $this->budget(20_00, $this->memberOf($staying));
        $whole = $this->budget(30_00);

        app(RemoveMember::class)->handle($this->memberOf($leaving));

        $this->assertEqualsCanonicalizing([$kept->id, $whole->id], Budget::pluck('id')->all());
        $this->assertNull(Budget::find($gone->id));
    }

    public function test_the_amount_is_stored_protected_and_unreadable_in_the_raw_database(): void
    {
        $budget = $this->budget(123_456_78);

        $raw = (string) DB::table('budgets')->where('id', $budget->id)->value('amount_minor');

        $this->assertNotSame('12345678', $raw);
        $this->assertStringNotContainsString('12345678', $raw);
        $this->assertSame(123_456_78, $budget->fresh()->amount_minor);
    }

    public function test_the_page_is_empty_and_welcoming_before_the_first_budget(): void
    {
        $this->page()->assertSee('There are no Budgets yet.')->assertSeeHtml('data-test="budget-add-form"');
    }

    public function test_when_everything_has_a_budget_the_form_says_so(): void
    {
        $this->budget(10_00);
        $this->budget(10_00, $this->memberOf($this->owner));
        foreach ($this->household->categories as $category) {
            $this->budget(10_00, $category);
        }

        $this->page()->assertSeeHtml('data-test="budget-all-set"')->assertDontSeeHtml('data-test="budget-add-form"');
    }
}
