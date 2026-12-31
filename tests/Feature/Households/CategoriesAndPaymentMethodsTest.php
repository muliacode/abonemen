<?php

namespace Tests\Feature\Households;

use App\Actions\Households\AddUserToHousehold;
use App\Actions\Households\DeleteCategory;
use App\Actions\Households\SaveCategory;
use App\Actions\Households\SeedCategories;
use App\Enums\HouseholdRole;
use App\Exceptions\ListItemException;
use App\Models\Category;
use App\Models\Household;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Everyone in a Household sees its Categories and Payment methods; an Editor (and an Owner) changes them.
 */
class CategoriesAndPaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->household = Household::factory()->create();
        app(SeedCategories::class)->handle($this->household, 'en');
    }

    private function userWith(HouseholdRole $role, ?Household $household = null): User
    {
        $user = User::factory()->create();
        app(AddUserToHousehold::class)->handle($household ?? $this->household, $user, $role);

        return $user;
    }

    private function list(string $kind, User $as, ?Household $household = null): Testable
    {
        return Livewire::actingAs($as)->test('household-list', ['household' => $household ?? $this->household, 'kind' => $kind]);
    }

    private function category(string $name): ?Category
    {
        return $this->household->categories()->get()->first(fn (Category $category) => $category->name === $name);
    }

    public function test_an_editor_and_an_owner_add_rename_and_delete_categories(): void
    {
        foreach ([HouseholdRole::Editor, HouseholdRole::Owner] as $role) {
            $list = $this->list('category', $this->userWith($role))
                ->set('newName', "Gym {$role->value}")
                ->call('add')
                ->assertHasNoErrors()
                ->assertSee("Gym {$role->value}");

            $category = $this->category("Gym {$role->value}");

            $list->call('edit', $category->id)
                ->set('editName', "Fitness {$role->value}")
                ->call('saveEdit')
                ->assertHasNoErrors()
                ->assertSee("Fitness {$role->value}");

            $list->call('confirmDelete', $category->id)->call('delete')->assertHasNoErrors();

            $this->assertNull($this->category("Fitness {$role->value}"));
        }
    }

    public function test_an_editor_adds_renames_and_deletes_payment_methods(): void
    {
        $list = $this->list('payment-method', $this->userWith(HouseholdRole::Editor))
            ->set('newName', 'Visa ending 42')
            ->call('add')
            ->assertHasNoErrors()
            ->assertSee('Visa ending 42');

        $method = $this->household->paymentMethods()->sole();

        $list->call('edit', $method->id)->set('editName', 'Mastercard ending 7')->call('saveEdit')->assertHasNoErrors();

        $this->assertSame('Mastercard ending 7', $this->household->paymentMethods()->sole()->name);

        $list->call('confirmDelete', $method->id)->call('delete');

        $this->assertSame(0, $this->household->paymentMethods()->count());
    }

    public function test_a_viewer_sees_the_lists_but_cannot_change_them(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $category = $this->category('Music');
        $method = PaymentMethod::factory()->for($this->household)->create(['name' => 'Visa ending 42']);

        $this->list('category', $viewer)->assertSee('Music')->assertDontSeeHtml('data-test="category-add-form"')->assertDontSeeHtml('data-test="category-edit-button"');
        $this->list('payment-method', $viewer)->assertSee('Visa ending 42')->assertDontSeeHtml('data-test="payment-method-add-form"')->assertDontSeeHtml('data-test="payment-method-delete-button"');

        $this->list('category', $viewer)->set('newName', 'Gym')->call('add')->assertForbidden();
        $this->list('category', $viewer)->call('edit', $category->id)->assertForbidden();
        $this->list('category', $viewer)->call('confirmDelete', $category->id)->assertForbidden();
        $this->list('payment-method', $viewer)->set('newName', 'Cash')->call('add')->assertForbidden();
        $this->list('payment-method', $viewer)->call('confirmDelete', $method->id)->assertForbidden();

        $this->assertSame('Music', $category->fresh()->name);
        $this->assertSame(1, $this->household->paymentMethods()->count());
        $this->assertNull($this->category('Gym'));
    }

    public function test_the_policy_gives_the_abilities_to_owners_and_editors_only(): void
    {
        foreach (['manageCategories', 'managePaymentMethods'] as $ability) {
            $this->assertTrue(Gate::forUser($this->userWith(HouseholdRole::Owner))->allows($ability, $this->household));
            $this->assertTrue(Gate::forUser($this->userWith(HouseholdRole::Editor))->allows($ability, $this->household));
            $this->assertFalse(Gate::forUser($this->userWith(HouseholdRole::Viewer))->allows($ability, $this->household));
            $this->assertFalse(Gate::forUser(User::factory()->create())->allows($ability, $this->household));
        }
    }

    public function test_the_page_opens_for_every_member_and_not_for_a_stranger(): void
    {
        foreach ([HouseholdRole::Owner, HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $this->actingAs($this->userWith($role))
                ->get(route('households.categories', $this->household))
                ->assertOk()
                ->assertSee('Streaming')
                ->assertSee('Categories, Tags and payment methods');
        }

        $this->actingAs(User::factory()->create())->get(route('households.categories', $this->household))->assertForbidden();
    }

    public function test_the_household_menu_links_to_the_page(): void
    {
        $this->actingAs($this->userWith(HouseholdRole::Viewer))
            ->get(route('households.members', $this->household))
            ->assertSee('data-test="household-categories-link"', false)
            ->assertSee(route('households.categories', $this->household), false);
    }

    public function test_a_name_is_unique_in_its_list_ignoring_case_and_spaces(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);

        $this->list('category', $editor)->set('newName', '  music ')->call('add')->assertHasErrors('newName');

        $this->assertSame(1, $this->household->categories()->get()->filter(fn (Category $category) => mb_strtolower($category->name) === 'music')->count());

        $this->list('category', $editor)->set('newName', 'Cinema')->call('add')->assertHasNoErrors();
        $this->list('category', $editor)->call('edit', $this->category('Cinema')->id)->set('editName', 'MUSIC')->call('saveEdit')->assertHasErrors('editName');

        $this->assertNotNull($this->category('Cinema'));
    }

    public function test_the_same_name_may_exist_as_a_category_and_a_payment_method_and_in_another_household(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $other = Household::factory()->create();
        app(SeedCategories::class)->handle($other, 'en');

        $this->list('payment-method', $editor)->set('newName', 'Music')->call('add')->assertHasNoErrors();
        $this->list('category', $this->userWith(HouseholdRole::Editor, $other), $other)->set('newName', 'Gym')->call('add')->assertHasNoErrors();
        $this->list('category', $editor)->set('newName', 'Gym')->call('add')->assertHasNoErrors();
    }

    public function test_renaming_to_the_same_name_with_other_capitals_is_allowed(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);

        $this->list('category', $editor)->call('edit', $this->category('Music')->id)->set('editName', 'MUSIC')->call('saveEdit')->assertHasNoErrors();

        $this->assertNotNull($this->category('MUSIC'));
    }

    public function test_a_name_is_required_and_not_too_long(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);

        $this->list('category', $editor)->set('newName', '')->call('add')->assertHasErrors('newName');
        $this->list('category', $editor)->set('newName', str_repeat('a', 101))->call('add')->assertHasErrors('newName');
        $this->list('payment-method', $editor)->set('newName', '   ')->call('add')->assertHasErrors('newName');
    }

    public function test_a_payment_method_is_a_label_and_refuses_what_looks_like_a_card_or_account_number(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);

        foreach (['4111 1111 1111 1111', '4111-1111-1111-1111', 'My card 4111111111111111', '123456789012', 'NL91 ABNA 0417 1643 00'] as $number) {
            $this->list('payment-method', $editor)->set('newName', $number)->call('add')->assertHasErrors('newName');
        }

        $this->list('payment-method', $editor)->set('newName', 'Visa ending 42')->call('add')->assertHasNoErrors();

        $this->assertSame(['Visa ending 42'], $this->household->paymentMethods()->get()->map->name->all());
    }

    public function test_the_category_subscriptions_fall_back_to_cannot_be_deleted_but_can_be_renamed(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $fallback = $this->household->fallbackCategory();

        $list = $this->list('category', $editor)->assertSeeHtml('data-test="fallback-note"');

        // Every Category has a delete button but the fallback.
        $this->assertSame($this->household->categories()->count() - 1, substr_count($list->html(), 'data-test="category-delete-button"'));

        $this->list('category', $editor)->call('confirmDelete', $fallback->id)->call('delete')->assertHasErrors('delete');

        $this->assertNotNull($fallback->fresh());

        $this->list('category', $editor)->call('edit', $fallback->id)->set('editName', 'Other')->call('saveEdit')->assertHasNoErrors();

        $this->assertTrue($fallback->fresh()->is_fallback);
        $this->assertSame('Other', $this->household->fallbackCategory()->name);
    }

    public function test_the_delete_dialog_names_the_fallback_even_for_a_household_that_has_none_yet(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $this->household->categories()->where('is_fallback', true)->delete();
        $music = $this->category('Music');

        $list = $this->list('category', $editor)->call('confirmDelete', $music->id);

        $this->assertSame('Uncategorised', $list->instance()->fallbackName);
        $this->assertSame(0, $this->household->categories()->where('is_fallback', true)->count(), 'Reading it creates nothing.');
    }

    public function test_the_delete_action_refuses_the_fallback_category(): void
    {
        $this->expectException(ListItemException::class);

        app(DeleteCategory::class)->handle($this->household->fallbackCategory());
    }

    public function test_deleting_an_already_deleted_category_does_nothing(): void
    {
        $category = $this->category('Music');
        Category::whereKey($category->id)->delete();

        app(DeleteCategory::class)->handle($category);

        $this->assertNull($this->category('Music'));
    }

    public function test_renaming_an_item_deleted_in_the_meantime_is_refused_instead_of_saying_saved(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $category = $this->category('Music');

        $list = $this->list('category', $editor)->call('edit', $category->id)->set('editName', 'Songs');

        Category::whereKey($category->id)->delete();

        $list->call('saveEdit')->assertNotFound();

        $this->assertNull($this->category('Songs'));
    }

    public function test_an_item_of_another_household_is_not_found_whatever_id_is_sent(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $other = Household::factory()->create();
        app(SeedCategories::class)->handle($other, 'en');
        $foreign = $other->categories()->first();
        $foreignMethod = PaymentMethod::factory()->for($other)->create();

        foreach (['edit', 'confirmDelete'] as $call) {
            $this->list('category', $editor)->call($call, $foreign->id)->assertNotFound();
        }

        $this->list('payment-method', $editor)->call('confirmDelete', $foreignMethod->id)->assertNotFound();

        $this->assertNotNull($foreign->fresh());
        $this->assertNotNull($foreignMethod->fresh());
    }

    public function test_an_editor_of_one_household_cannot_change_another(): void
    {
        $other = Household::factory()->create();
        $editor = $this->userWith(HouseholdRole::Editor);

        Livewire::actingAs($editor)->test('household-list', ['household' => $other, 'kind' => 'category'])->assertForbidden();
    }

    public function test_the_list_is_in_a_known_order_with_the_fallback_last(): void
    {
        $names = $this->list('category', $this->userWith(HouseholdRole::Viewer))->instance()->items->map->name->all();

        $this->assertSame('Uncategorised', end($names));
        $this->assertSame(array_slice($names, 0, -1), collect(array_slice($names, 0, -1))->sortBy(fn (string $name) => mb_strtolower($name))->values()->all());
    }

    public function test_names_and_labels_are_unreadable_in_the_raw_database_but_read_back_by_the_app(): void
    {
        app(SaveCategory::class)->create($this->household, 'Zwembadabonnement');
        PaymentMethod::factory()->for($this->household)->create(['name' => 'Rekening Oosterhuis']);

        $this->assertStringNotContainsString('Zwembad', json_encode(DB::table('categories')->get()));
        $this->assertStringNotContainsString('Streaming', json_encode(DB::table('categories')->get()));
        $this->assertStringNotContainsString('Oosterhuis', json_encode(DB::table('payment_methods')->get()));

        $this->assertNotNull($this->category('Zwembadabonnement'));
        $this->assertSame('Rekening Oosterhuis', $this->household->paymentMethods()->sole()->name);
    }

    public function test_deleting_a_household_removes_its_lists(): void
    {
        PaymentMethod::factory()->for($this->household)->create();

        $this->household->delete();

        $this->assertSame(0, Category::count());
        $this->assertSame(0, PaymentMethod::count());
    }
}
