<?php

namespace Tests\Feature\Tags;

use App\Actions\Subscriptions\SyncSubscriptionTags;
use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * An Editor puts any number of Tags on a Subscription while adding or changing it, making new ones by typing them.
 */
class TagsOnASubscriptionTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function add(?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('subscription-form', ['household' => $this->household])
            ->set('name', 'Netflix')
            ->set('price', '15.99')
            ->set('nextPaymentDate', now()->addDays(10)->format('Y-m-d'));
    }

    private function edit(Subscription $subscription, ?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function tag(string $name): Tag
    {
        return Tag::factory()->create(['household_id' => $this->household->id, 'name' => $name]);
    }

    /**
     * @return list<string>
     */
    private function tagsOf(Subscription $subscription): array
    {
        return $subscription->tags()->get()->map(fn (Tag $tag) => $tag->name)->sort()->values()->all();
    }

    private function type(Testable $form, string $name): Testable
    {
        return $form->set('tagInput', $name)->call('addTag');
    }

    public function test_an_editor_adds_any_number_of_tags_and_new_ones_are_made_on_the_fly(): void
    {
        $this->tag('Family');
        $editor = $this->userWith(HouseholdRole::Editor);

        $form = $this->add($editor);
        foreach (['Family', 'Streaming night', 'Shared', 'Kids', 'Work'] as $name) {
            $form = $this->type($form, $name)->assertHasNoErrors();
        }
        $form->call('save')->assertHasNoErrors();

        $subscription = Subscription::sole();

        $this->assertSame(['Family', 'Kids', 'Shared', 'Streaming night', 'Work'], $this->tagsOf($subscription));
        $this->assertSame(5, $this->household->tags()->count());
    }

    public function test_a_tag_is_added_once_whatever_case_and_spaces_it_is_typed_in(): void
    {
        $this->tag('Family');

        $form = $this->add();
        $form = $this->type($form, ' family ');
        $form = $this->type($form, 'FAMILY');
        $form = $this->type($form, 'Holiday');
        $form = $this->type($form, 'holiday');

        $this->assertSame(['Family', 'Holiday'], $form->get('tags'));

        $form->call('save');

        $this->assertSame(['Family', 'Holiday'], $this->tagsOf(Subscription::sole()));
        $this->assertSame(2, $this->household->tags()->count());
    }

    public function test_a_tag_typed_but_not_added_is_added_when_saving(): void
    {
        $this->add()->set('tagInput', 'Family')->call('save')->assertHasNoErrors();

        $this->assertSame(['Family'], $this->tagsOf(Subscription::sole()));
    }

    public function test_a_subscription_needs_no_tags(): void
    {
        $this->add()->call('save')->assertHasNoErrors();

        $this->assertSame([], $this->tagsOf(Subscription::sole()));
        $this->assertSame(0, Tag::count());
    }

    public function test_changing_a_subscription_shows_its_tags_and_saving_changes_them(): void
    {
        $subscription = $this->subscription();
        $family = $this->tag('Family');
        $work = $this->tag('Work');
        $subscription->tags()->attach([$family->id, $work->id]);

        $form = $this->edit($subscription);

        $this->assertSame(['Family', 'Work'], $form->get('tags'));
        $form->assertSee('data-test="subscription-tag-chip"', false);

        $form->call('removeTag', 0);
        $form = $this->type($form, 'Kids');
        $form->call('save')->assertHasNoErrors();

        $this->assertSame(['Kids', 'Work'], $this->tagsOf($subscription));
        // Removing a Tag from a Subscription never deletes it.
        $this->assertNotNull($family->fresh());
    }

    public function test_removing_every_tag_leaves_the_subscription_with_none(): void
    {
        $subscription = $this->subscription();
        $subscription->tags()->attach($this->tag('Family')->id);

        $this->edit($subscription)->call('removeTag', 0)->call('save')->assertHasNoErrors();

        $this->assertSame([], $this->tagsOf($subscription));
    }

    public function test_adding_and_removing_a_tag_is_announced(): void
    {
        $form = $this->type($this->add(), 'Family');

        $form->assertSeeHtmlInOrder(['role="status"', 'data-test="subscription-tag-announcement"', 'Added the Tag Family.']);

        $form->call('removeTag', 0)->assertSee('Removed the Tag Family.');

        $this->type($form, 'Family');
        $this->type($form, 'family')->assertSee('Family is already there.');
    }

    public function test_every_chip_has_a_labelled_button_that_removes_it(): void
    {
        $this->type($this->add(), 'Family')
            ->assertSeeHtml('aria-label="Remove the Tag Family"')
            ->assertSeeHtml('aria-label="Tags on this Subscription"')
            ->assertSeeHtml('list="subscription-tag-suggestions"');
    }

    public function test_the_households_tags_are_offered_while_typing_except_the_ones_already_chosen(): void
    {
        $this->tag('Family');
        $this->tag('Work');

        $form = $this->add();

        $this->assertSame(['Family', 'Work'], $form->instance()->tagSuggestions);

        $this->type($form, 'family');

        $this->assertSame(['Work'], $form->instance()->tagSuggestions);
    }

    public function test_a_name_that_is_empty_or_too_long_is_refused_at_the_tags_field(): void
    {
        $form = $this->add();

        $this->type($form, str_repeat('a', 101))->assertHasErrors(['tagInput']);
        $this->assertSame([], $form->get('tags'));

        $form->set('tagInput', '   ')->call('addTag')->assertHasNoErrors();
        $this->assertSame([], $form->get('tags'));

        // Saving with it still typed stops at the field, and nothing is saved.
        $this->add()->set('tagInput', str_repeat('a', 101))->call('save')->assertHasErrors(['tagInput']);
        $this->assertSame(0, Subscription::count());
    }

    public function test_a_subscription_carries_a_limited_number_of_tags(): void
    {
        $form = $this->add()->set('tags', array_map(fn (int $number) => "Tag {$number}", range(1, SyncSubscriptionTags::MAX)));

        $this->type($form, 'One too many')->assertHasErrors(['tagInput']);
        $this->assertCount(SyncSubscriptionTags::MAX, $form->get('tags'));

        // A name it already has is not a new one.
        $this->type($form, 'tag 1')->assertHasNoErrors();
    }

    public function test_more_tags_than_the_limit_sent_in_one_save_are_refused_and_nothing_is_made(): void
    {
        $names = array_map(fn (int $number) => "Tag {$number}", range(1, SyncSubscriptionTags::MAX + 1));

        $this->add()->set('tags', $names)->call('save')->assertHasErrors(['tagInput']);

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, Tag::count());

        $this->expectException(\InvalidArgumentException::class);

        app(SyncSubscriptionTags::class)->handle($this->subscription(), $names);
    }

    public function test_tampered_chips_are_read_again_as_names_of_tags(): void
    {
        $form = $this->add()->set('tags', ['Family', ' family ', '', str_repeat('b', 101)]);

        $form->call('save')->assertHasErrors(['tagInput']);
        $this->assertSame(0, Subscription::count());

        $this->add()->set('tags', ['Family', ' family ', ''])->call('save')->assertHasNoErrors();
        $this->assertSame(['Family'], $this->tagsOf(Subscription::sole()));
        $this->assertSame(1, Tag::count());
    }

    public function test_a_viewer_cannot_open_the_form_or_save_tags(): void
    {
        $subscription = $this->subscription();
        $viewer = $this->userWith(HouseholdRole::Viewer);

        Livewire::actingAs($viewer)->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription->id])->assertForbidden();
        Livewire::actingAs($viewer)->test('subscription-form', ['household' => $this->household])->assertForbidden();
    }

    /**
     * A role that changes only its own Subscriptions (what the Contributor will be) holds no right to manage Tags.
     */
    private function ownOnly(): User
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'own-only', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo(
            Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::All), 'web'),
            Permission::findOrCreate(HouseholdPermission::WriteData->named(PermissionScope::Own), 'web'),
        );
        $user->assignHouseholdRole($this->household, 'own-only');

        return $user->fresh();
    }

    public function test_someone_who_may_change_a_subscription_but_not_manage_tags_chooses_only_existing_ones(): void
    {
        $this->tag('Family');
        $user = $this->ownOnly();

        $form = $this->add($user);

        $this->type($form, 'Brand new')->assertHasErrors(['tagInput']);
        $this->assertSame([], $form->get('tags'));
        $this->assertSame(1, Tag::count());

        $this->type($form, 'family')->assertHasNoErrors();
        $form->call('save')->assertHasNoErrors();

        $this->assertSame(['Family'], $this->tagsOf(Subscription::sole()));
        $this->assertSame(1, Tag::count());
    }

    public function test_the_policy_withholds_manage_tags_from_that_role(): void
    {
        $this->assertFalse(\Gate::forUser($this->ownOnly())->allows('manageTags', $this->household));
    }

    public function test_someone_who_may_only_change_their_own_cannot_tag_another_ones_subscription(): void
    {
        $others = $this->subscription();

        $this->edit($others, $this->ownOnly())->assertForbidden();
    }

    public function test_tags_of_another_household_are_never_attached(): void
    {
        $other = Household::factory()->create();
        $foreign = Tag::factory()->create(['household_id' => $other->id, 'name' => 'Family']);
        $subscription = $this->subscription();

        app(SyncSubscriptionTags::class)->handle($subscription, ['Family']);

        $attached = $subscription->tags()->sole();

        $this->assertNotSame($foreign->id, $attached->id);
        $this->assertSame($this->household->id, $attached->household_id);
        $this->assertSame(0, $foreign->subscriptions()->count());
    }

    public function test_tags_left_alone_when_the_details_say_nothing_about_them(): void
    {
        $subscription = $this->subscription();
        $subscription->tags()->attach($this->tag('Family')->id);

        $this->edit($subscription)->set('name', 'Renamed')->call('save')->assertHasNoErrors();

        // The form always sends the tags it shows, so they are kept.
        $this->assertSame(['Family'], $this->tagsOf($subscription));
    }

    public function test_the_subscription_page_names_its_tags(): void
    {
        $subscription = $this->subscription();
        $subscription->tags()->attach([$this->tag('Work')->id, $this->tag('Family')->id]);

        $this->actingAs($this->userWith(HouseholdRole::Viewer))
            ->get(route('subscriptions.show', [$this->household, $subscription->id]))
            ->assertOk()
            ->assertSeeInOrder(['Tags', 'Family, Work']);
    }
}
