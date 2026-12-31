<?php

namespace Tests\Feature\Tags;

use App\Actions\Households\DeleteTag;
use App\Actions\Households\SaveTag;
use App\Enums\HouseholdRole;
use App\Exceptions\ListItemException;
use App\Models\Household;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Everyone in a Household sees its Tags; an Owner and an Editor add, rename and delete them on the same page as
 * Categories and Payment methods.
 */
class ManagingTagsTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function tags(User $as, ?Household $household = null): Testable
    {
        return Livewire::actingAs($as)->test('household-list', ['household' => $household ?? $this->household, 'kind' => 'tag']);
    }

    private function tag(string $name, ?Household $household = null): Tag
    {
        return Tag::factory()->create(['household_id' => ($household ?? $this->household)->id, 'name' => $name]);
    }

    private function names(?Household $household = null): array
    {
        return ($household ?? $this->household)->tags()->get()->map(fn (Tag $tag) => $tag->name)->sort()->values()->all();
    }

    public function test_an_owner_and_an_editor_add_rename_and_delete_tags(): void
    {
        foreach ([HouseholdRole::Owner, HouseholdRole::Editor] as $role) {
            $list = $this->tags($this->userWith($role))
                ->set('newName', "Family {$role->value}")
                ->call('add')
                ->assertHasNoErrors()
                ->assertSee("Family {$role->value}");

            $tag = $this->household->tags()->get()->first(fn (Tag $tag) => $tag->name === "Family {$role->value}");

            $list->call('edit', $tag->id)->set('editName', "Home {$role->value}")->call('saveEdit')->assertHasNoErrors()->assertSee("Home {$role->value}");

            $this->assertContains("Home {$role->value}", $this->names());

            $list->call('confirmDelete', $tag->id)->call('delete')->assertHasNoErrors();

            $this->assertNotContains("Home {$role->value}", $this->names());
        }
    }

    public function test_a_viewer_sees_the_tags_but_cannot_change_them(): void
    {
        $tag = $this->tag('Family');
        $viewer = $this->userWith(HouseholdRole::Viewer);

        $this->tags($viewer)->assertSee('Family')->assertDontSeeHtml('data-test="tag-add-form"')->assertDontSeeHtml('data-test="tag-edit-button"')->assertDontSeeHtml('data-test="tag-delete-button"');

        $this->tags($viewer)->set('newName', 'Work')->call('add')->assertForbidden();
        $this->tags($viewer)->call('edit', $tag->id)->assertForbidden();
        $this->tags($viewer)->call('confirmDelete', $tag->id)->assertForbidden();

        $this->assertSame(['Family'], $this->names());
    }

    public function test_the_policy_gives_the_ability_to_owners_and_editors_only(): void
    {
        $this->assertTrue(Gate::forUser($this->owner)->allows('manageTags', $this->household));
        $this->assertTrue(Gate::forUser($this->userWith(HouseholdRole::Editor))->allows('manageTags', $this->household));
        $this->assertFalse(Gate::forUser($this->userWith(HouseholdRole::Viewer))->allows('manageTags', $this->household));
        $this->assertFalse(Gate::forUser(User::factory()->create())->allows('manageTags', $this->household));
    }

    public function test_the_page_shows_tags_to_every_member_and_not_to_a_stranger(): void
    {
        $this->tag('Family');

        foreach ([HouseholdRole::Owner, HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $this->actingAs($this->userWith($role))
                ->get(route('households.categories', $this->household))
                ->assertOk()
                ->assertSee('data-test="tag-list"', false)
                ->assertSee('Family');
        }

        $this->actingAs(User::factory()->create())->get(route('households.categories', $this->household))->assertForbidden();
    }

    public function test_a_name_is_unique_in_the_household_ignoring_case_and_spaces(): void
    {
        $this->tag('Family');
        $other = $this->tag('Work');

        $list = $this->tags($this->owner);

        $list->set('newName', '  fAMILY ')->call('add')->assertHasErrors(['newName']);
        $list->call('edit', $other->id)->set('editName', 'family')->call('saveEdit')->assertHasErrors(['editName']);

        $this->assertSame(['Family', 'Work'], $this->names());

        // The same name in another Household is fine, and so is renaming a Tag to itself in another case.
        $this->tag('family', Household::factory()->create());
        $list->set('editName', 'WORK')->call('saveEdit')->assertHasNoErrors();

        $this->assertSame(['Family', 'WORK'], $this->names());
    }

    public function test_a_name_has_the_same_length_rules_as_a_category(): void
    {
        $this->tags($this->owner)->set('newName', '')->call('add')->assertHasErrors(['newName' => 'required']);
        $this->tags($this->owner)->set('newName', str_repeat('a', 101))->call('add')->assertHasErrors(['newName' => 'max']);
        $this->tags($this->owner)->set('newName', str_repeat('a', 100))->call('add')->assertHasNoErrors();
    }

    public function test_the_action_refuses_a_name_that_is_taken(): void
    {
        $this->tag('Family');

        $this->expectException(ListItemException::class);

        app(SaveTag::class)->create($this->household, ' family');
    }

    public function test_deleting_a_tag_only_detaches_it(): void
    {
        $family = $this->tag('Family');
        $work = $this->tag('Work');
        $subscription = $this->subscription(['name' => 'Netflix']);
        $subscription->tags()->attach([$family->id, $work->id]);

        app(DeleteTag::class)->handle($family);

        $this->assertNull(Tag::find($family->id));
        $this->assertSame(0, DB::table('subscription_tag')->where('tag_id', $family->id)->count());

        $subscription->refresh();

        $this->assertSame('Netflix', $subscription->name);
        $this->assertSame(['Work'], $subscription->tags()->get()->map(fn (Tag $tag) => $tag->name)->all());
    }

    public function test_deleting_a_subscription_leaves_its_tags_for_the_others(): void
    {
        $family = $this->tag('Family');
        $first = $this->subscription();
        $second = $this->subscription();
        $first->tags()->attach($family->id);
        $second->tags()->attach($family->id);

        $first->delete();

        $this->assertNotNull($family->fresh());
        $this->assertSame([$second->id], DB::table('subscription_tag')->pluck('subscription_id')->all());
    }

    public function test_the_delete_dialog_says_the_subscriptions_stay(): void
    {
        $tag = $this->tag('Family');

        $this->tags($this->owner)->call('confirmDelete', $tag->id)->assertSee('It is taken off every Subscription that has it. The Subscriptions stay.');
    }

    public function test_a_tag_of_another_household_cannot_be_reached_by_id(): void
    {
        $elsewhere = $this->tag('Elsewhere', $other = Household::factory()->create());

        $this->tags($this->owner)->call('edit', $elsewhere->id)->assertNotFound();
        $this->tags($this->owner)->call('confirmDelete', $elsewhere->id)->assertNotFound();

        $this->assertSame(['Elsewhere'], $this->names($other));
    }

    public function test_deleting_the_household_takes_its_tags_and_links_with_it(): void
    {
        $family = $this->tag('Family');
        $this->subscription()->tags()->attach($family->id);

        $this->household->delete();

        $this->assertSame(0, Tag::count());
        $this->assertSame(0, DB::table('subscription_tag')->count());
    }

    public function test_tag_names_are_stored_protected(): void
    {
        $this->tags($this->owner)->set('newName', 'Secret holiday plan')->call('add')->assertHasNoErrors();

        $raw = DB::table('tags')->where('household_id', $this->household->id)->value('name');

        $this->assertNotSame('Secret holiday plan', $raw);
        $this->assertStringNotContainsString('holiday', (string) $raw);
        $this->assertSame('Secret holiday plan', Tag::sole()->name);
    }
}
