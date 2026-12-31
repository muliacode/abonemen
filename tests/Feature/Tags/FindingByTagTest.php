<?php

namespace Tests\Feature\Tags;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Household;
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
 * The Subscription list shows Tags quietly, filters by one and finds them by search, over what the person may read.
 */
class FindingByTagTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    private Tag $family;

    private Tag $work;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();

        $this->family = Tag::factory()->create(['household_id' => $this->household->id, 'name' => 'Family']);
        $this->work = Tag::factory()->create(['household_id' => $this->household->id, 'name' => 'Work']);

        $this->subscription(['name' => 'Netflix'])->tags()->attach($this->family->id);
        $this->subscription(['name' => 'Slack'])->tags()->attach($this->work->id);
        $this->subscription(['name' => 'Notion'])->tags()->attach([$this->family->id, $this->work->id]);
        $this->subscription(['name' => 'Gym']);
    }

    private function list(?User $as = null, array $query = []): Testable
    {
        return Livewire::withQueryParams($query)->actingAs($as ?? $this->owner)->test('pages::subscriptions.index', ['current_household' => $this->household]);
    }

    /**
     * @return list<string>
     */
    private function names(Testable $list): array
    {
        return $list->instance()->rows->pluck('name')->sort()->values()->all();
    }

    public function test_the_list_filters_by_a_tag(): void
    {
        $this->assertSame(['Netflix', 'Notion'], $this->names($this->list(query: ['tag' => (string) $this->family->id])));
        $this->assertSame(['Notion', 'Slack'], $this->names($this->list(query: ['tag' => (string) $this->work->id])));
        $this->assertSame(['Gym', 'Netflix', 'Notion', 'Slack'], $this->names($this->list()));
    }

    public function test_a_tag_filter_combines_with_the_other_filters_and_the_search(): void
    {
        $this->assertSame(['Notion'], $this->names($this->list(query: ['tag' => (string) $this->family->id])->set('search', 'noti')));
        $this->assertSame([], $this->names($this->list(query: ['tag' => (string) $this->family->id, 'status' => 'ended'])));
    }

    public function test_the_filter_lists_the_households_tags_and_is_in_the_address_without_a_name(): void
    {
        $this->list()
            ->assertSeeHtml('data-test="subscription-filter-tag"')
            ->assertSee('Family')
            ->assertSee('Work')
            ->set('tag', (string) $this->work->id)
            ->assertSet('tag', (string) $this->work->id)
            ->call('clearFilters')
            ->assertSet('tag', '');
    }

    public function test_the_tag_filter_is_left_out_when_the_household_has_no_tags(): void
    {
        $other = Household::factory()->create(['main_currency' => 'EUR']);
        $user = $this->userWith(HouseholdRole::Owner, $other);
        $this->subscription(['holder_id' => $this->memberOf($user, $other)->id, 'category_id' => $other->fallbackCategory()->id], $other);

        Livewire::actingAs($user)->test('pages::subscriptions.index', ['current_household' => $other])->assertDontSeeHtml('data-test="subscription-filter-tag"');
    }

    public function test_search_finds_a_subscription_by_its_tag_in_any_case(): void
    {
        $this->assertSame(['Netflix', 'Notion'], $this->names($this->list()->set('search', 'FAMIL')));
        $this->assertSame(['Notion', 'Slack'], $this->names($this->list()->set('search', 'work')));
        $this->assertSame([], $this->names($this->list()->set('search', 'nothing like this')));
    }

    public function test_searching_by_tag_works_in_memory_and_never_puts_the_term_into_the_database_query(): void
    {
        \DB::enableQueryLog();
        $this->names($this->list()->set('search', 'family'));
        $queries = json_encode(\DB::getQueryLog());
        \DB::disableQueryLog();

        $this->assertStringNotContainsString('family', strtolower($queries));
    }

    public function test_the_list_names_the_tags_of_each_subscription_quietly_and_sorted(): void
    {
        $this->list()->assertSeeHtmlInOrder(['Notion', 'data-test="subscription-tags"', 'Tags: Family, Work']);
    }

    public function test_a_row_without_tags_has_no_tags_line(): void
    {
        $list = $this->list(query: ['q' => ''])->set('search', 'gym');

        $list->assertSee('Gym')->assertDontSeeHtml('data-test="subscription-tags"');
    }

    public function test_the_list_loads_tags_once_for_every_row(): void
    {
        \DB::enableQueryLog();
        $this->list()->instance()->rows;
        $tagQueries = collect(\DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'subscription_tag'))->count();
        \DB::disableQueryLog();

        $this->assertSame(1, $tagQueries);
    }

    public function test_filtering_and_searching_by_tag_honour_what_the_person_may_read(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'self-only', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo(Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Own), 'web'));
        $user->assignHouseholdRole($this->household, 'self-only');
        $user = $user->fresh();

        $mine = $this->subscription(['name' => 'Mine', 'holder_id' => $this->memberOf($user)->id]);
        $mine->tags()->attach($this->family->id);

        // The Tags are the Household's, so the person still sees them to choose from, but only their own Subscriptions answer.
        $filtered = $this->list($user, ['tag' => (string) $this->family->id]);

        $this->assertSame(['Mine'], $this->names($filtered));
        $this->assertSame(['Mine'], $this->names($this->list($user)->set('search', 'family')));
        $this->assertSame([], $this->names($this->list($user, ['tag' => (string) $this->work->id])));
        $this->assertSame(['Mine'], $this->names($this->list($user)));
    }

    public function test_a_tag_of_another_household_filters_nothing_here(): void
    {
        $foreign = Tag::factory()->create(['household_id' => Household::factory()->create()->id, 'name' => 'Family']);

        $this->assertSame([], $this->names($this->list(query: ['tag' => (string) $foreign->id])));
    }

    public function test_a_viewer_filters_and_searches_by_tag_too(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);

        $this->assertSame(['Netflix', 'Notion'], $this->names($this->list($viewer, ['tag' => (string) $this->family->id])));
    }
}
