<?php

namespace Tests\Feature\Households;

use App\Actions\Households\AcceptInvite;
use App\Actions\Households\ChangeMemberRole;
use App\Actions\Households\CreateInvite;
use App\Actions\Households\RemoveMember;
use App\Actions\Households\SyncDefaultRoles;
use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Household;
use App\Models\User;
use App\Support\ContributorRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The Contributor role: the permissions it holds, how it is given (Invite, role change), that it is each Household's own
 * so that the Owner's choice about deleting stays in one Household, and where the Owner makes that choice.
 */
class ContributorRoleTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    /**
     * @return array<string, list<PermissionScope>>
     */
    private function scopesOf(User $user, ?Household $household = null): array
    {
        $household ??= $this->household;

        return collect(HouseholdPermission::cases())
            ->filter(fn (HouseholdPermission $permission) => $permission->isScoped())
            ->mapWithKeys(fn (HouseholdPermission $permission) => [$permission->value => $user->householdPermissionScopes($household, $permission)])
            ->all();
    }

    public function test_the_four_roles_are_listed_owner_editor_contributor_viewer_each_with_a_plain_sentence(): void
    {
        $this->assertSame(['owner', 'editor', 'contributor', 'viewer'], array_map(fn (HouseholdRole $role) => $role->value, HouseholdRole::cases()));

        foreach (HouseholdRole::cases() as $role) {
            $this->assertNotSame('', $role->label());
            $this->assertStringEndsWith('.', $role->description());
            $this->assertSame(1, substr_count($role->description(), '. ') + 1, "{$role->value} has one sentence");
        }
    }

    /**
     * The whole matrix, one row per role: which scopes of each permission the role holds. Read a row as the answer to
     * "what does this role hold?"; the policy tests prove what each cell does.
     */
    public function test_the_permission_matrix_of_the_default_roles(): void
    {
        $matrix = [
            'owner' => ['data.read' => [PermissionScope::All], 'data.write' => [PermissionScope::All], 'data.delete' => [PermissionScope::All]],
            'editor' => ['data.read' => [PermissionScope::All], 'data.write' => [PermissionScope::All], 'data.delete' => [PermissionScope::All]],
            'contributor' => ['data.read' => [PermissionScope::Visible], 'data.write' => [PermissionScope::Own], 'data.delete' => []],
            'viewer' => ['data.read' => [PermissionScope::Visible], 'data.write' => [], 'data.delete' => []],
        ];

        foreach ($matrix as $role => $expected) {
            $user = $this->userWith(HouseholdRole::from($role));

            $this->assertEquals($expected, $this->scopesOf($user), $role);
            $this->assertSame($role === 'owner', $user->hasHouseholdPermission($this->household, HouseholdPermission::ManageHousehold), "{$role} manages the Household");
        }
    }

    public function test_a_contributor_role_is_made_for_the_household_with_deleting_off(): void
    {
        $user = $this->userWith(HouseholdRole::Contributor);

        $role = Role::query()->where('name', 'contributor')->where('household_id', $this->household->id)->sole();

        $this->assertSame(HouseholdRole::Contributor, $user->householdRole($this->household));
        $this->assertEqualsCanonicalizing(HouseholdRole::Contributor->permissions(), $role->permissions->pluck('name')->all());
        $this->assertFalse(app(ContributorRole::class)->mayDelete($this->household));
    }

    public function test_the_contributor_role_is_not_shared_between_households(): void
    {
        $other = Household::factory()->create();
        $first = $this->userWith(HouseholdRole::Contributor);
        $second = $this->userWith(HouseholdRole::Contributor, $other);

        app(ContributorRole::class)->allowDelete($this->household, true);

        $this->assertSame(2, Role::query()->where('name', 'contributor')->count());
        $this->assertContains(PermissionScope::Own, $first->fresh()->householdPermissionScopes($this->household, HouseholdPermission::DeleteData));
        $this->assertSame([], $second->fresh()->householdPermissionScopes($other, HouseholdPermission::DeleteData));
        $this->assertFalse(app(ContributorRole::class)->mayDelete($other));
    }

    public function test_someone_who_is_a_contributor_here_holds_nothing_in_another_household(): void
    {
        $user = $this->userWith(HouseholdRole::Contributor);
        $other = Household::factory()->create();

        $this->assertSame([], $this->scopesOf($user, $other)['data.write']);
        $this->assertNull($user->householdRole($other));
    }

    public function test_deleting_is_switched_on_and_off_without_touching_the_rest_of_the_role(): void
    {
        $user = $this->userWith(HouseholdRole::Contributor);
        $contributors = app(ContributorRole::class);

        $contributors->allowDelete($this->household, true);

        $this->assertTrue($contributors->mayDelete($this->household));
        $this->assertSame([PermissionScope::Own], $user->fresh()->householdPermissionScopes($this->household, HouseholdPermission::DeleteData));
        $this->assertSame([PermissionScope::Own], $user->fresh()->householdPermissionScopes($this->household, HouseholdPermission::WriteData));

        $contributors->allowDelete($this->household, false);

        $this->assertFalse($contributors->mayDelete($this->household));
        $this->assertSame([], $user->fresh()->householdPermissionScopes($this->household, HouseholdPermission::DeleteData));
        $this->assertSame([PermissionScope::Own], $user->fresh()->householdPermissionScopes($this->household, HouseholdPermission::WriteData));
    }

    public function test_a_choice_to_allow_deleting_survives_the_role_being_given_again(): void
    {
        app(ContributorRole::class)->allowDelete($this->household, true);

        $this->userWith(HouseholdRole::Contributor);

        $this->assertTrue(app(ContributorRole::class)->mayDelete($this->household));
        $this->assertSame(1, Role::query()->where('name', 'contributor')->count());
    }

    public function test_the_migration_gives_each_household_its_contributor_role_and_leaves_every_other_role_alone(): void
    {
        $second = Household::factory()->create();
        $editor = $this->userWith(HouseholdRole::Editor);
        $viewer = $this->userWith(HouseholdRole::Viewer);
        Role::query()->where('name', 'contributor')->delete();

        $migration = require database_path('migrations/2027_01_05_093011_add_contributor_role_to_households.php');
        $migration->up();
        $migration->up();

        foreach ([$this->household, $second] as $household) {
            $this->assertSame(1, Role::query()->where('name', 'contributor')->where('household_id', $household->id)->count());
            $this->assertFalse(app(ContributorRole::class)->mayDelete($household));
        }

        $this->assertSame(HouseholdRole::Editor, $editor->fresh()->householdRole($this->household));
        $this->assertSame(HouseholdRole::Viewer, $viewer->fresh()->householdRole($this->household));
        $this->assertSame([PermissionScope::All], $editor->fresh()->householdPermissionScopes($this->household, HouseholdPermission::WriteData));
        $this->assertSame([PermissionScope::Visible], $viewer->fresh()->householdPermissionScopes($this->household, HouseholdPermission::ReadData));
        $this->assertSame([], $viewer->fresh()->householdPermissionScopes($this->household, HouseholdPermission::WriteData));
    }

    public function test_running_the_migration_again_keeps_a_household_that_switched_deleting_on(): void
    {
        $contributor = $this->userWith(HouseholdRole::Contributor);
        app(ContributorRole::class)->allowDelete($this->household, true);

        $migration = require database_path('migrations/2027_01_05_093011_add_contributor_role_to_households.php');
        $migration->up();

        $this->assertTrue(app(ContributorRole::class)->mayDelete($this->household));
        $this->assertSame(HouseholdRole::Contributor, $contributor->fresh()->householdRole($this->household));
        $this->assertSame(1, Role::query()->where('name', 'contributor')->where('household_id', $this->household->id)->count());
    }

    public function test_syncing_the_shared_roles_never_makes_a_shared_contributor_role(): void
    {
        app(SyncDefaultRoles::class)->handle();

        $this->assertSame(0, Role::query()->where('name', 'contributor')->whereNull('household_id')->count());
    }

    public function test_an_invite_can_give_the_contributor_role(): void
    {
        $created = app(CreateInvite::class)->handle($this->household, $this->owner, 'ada@example.com', HouseholdRole::Contributor);
        $ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);

        $member = app(AcceptInvite::class)->handle($created->token, $ada, null);

        $this->assertSame(HouseholdRole::Contributor, $ada->fresh()->householdRole($this->household));
        $this->assertSame([PermissionScope::Own], $ada->fresh()->householdPermissionScopes($this->household, HouseholdPermission::WriteData));
        $this->assertTrue($member->household->is($this->household));
    }

    public function test_the_invite_form_offers_the_four_roles_each_with_its_sentence_and_takes_contributor(): void
    {
        $section = Livewire::actingAs($this->owner)->test('household-invites', ['household' => $this->household]);

        $section->assertSeeHtmlInOrder(['value="owner"', 'value="editor"', 'value="contributor"', 'value="viewer"']);

        foreach (HouseholdRole::cases() as $role) {
            $section->assertSee($role->label())->assertSee($role->description());
        }

        $section->set('email', 'ada@example.com')->set('role', 'contributor')->call('invite')->assertHasNoErrors();

        $this->assertSame(HouseholdRole::Contributor, $this->household->invites()->sole()->role);
    }

    public function test_an_owner_changes_a_users_role_to_contributor_and_back(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $member = $this->memberOf($viewer);

        $page = Livewire::actingAs($this->owner)->test('pages::households.members', ['household' => $this->household]);
        $page->call('edit', $member->id);

        foreach (HouseholdRole::cases() as $role) {
            $page->assertSee($role->description());
        }

        $page->set('editRole', 'contributor')->call('saveEdit')->assertHasNoErrors();

        $this->assertSame(HouseholdRole::Contributor, $viewer->fresh()->householdRole($this->household));
        $this->assertSame([PermissionScope::Own], $viewer->fresh()->householdPermissionScopes($this->household, HouseholdPermission::WriteData));

        app(ChangeMemberRole::class)->handle($member, HouseholdRole::Viewer);

        $this->assertSame(HouseholdRole::Viewer, $viewer->fresh()->householdRole($this->household));
        $this->assertSame([], $viewer->fresh()->householdPermissionScopes($this->household, HouseholdPermission::WriteData));
    }

    public function test_the_last_owner_cannot_be_made_a_contributor(): void
    {
        $member = $this->memberOf($this->owner);

        Livewire::actingAs($this->owner)->test('pages::households.members', ['household' => $this->household])
            ->call('edit', $member->id)->set('editRole', 'contributor')->call('saveEdit')->assertHasErrors('editRole');

        $this->assertSame(HouseholdRole::Owner, $this->owner->fresh()->householdRole($this->household));
    }

    public function test_the_role_is_removed_with_the_member(): void
    {
        $contributor = $this->userWith(HouseholdRole::Contributor);

        app(RemoveMember::class)->handle($this->memberOf($contributor));

        $this->assertNull($contributor->fresh()->householdRole($this->household));
        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $contributor->id)->count());
    }

    public function test_an_owner_switches_deleting_on_and_off_from_the_household_details(): void
    {
        $page = Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household]);

        $page->assertSet('contributorsMayDelete', false)->assertSee('Contributors may delete their own subscriptions');

        $page->set('contributorsMayDelete', true)->call('updateHousehold')->assertHasNoErrors();
        $this->assertTrue(app(ContributorRole::class)->mayDelete($this->household));

        Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household])->assertSet('contributorsMayDelete', true)
            ->set('contributorsMayDelete', false)->call('updateHousehold');
        $this->assertFalse(app(ContributorRole::class)->mayDelete($this->household));
    }

    public function test_nobody_but_an_owner_can_switch_deleting_on(): void
    {
        foreach ([HouseholdRole::Editor, HouseholdRole::Contributor, HouseholdRole::Viewer] as $role) {
            Livewire::actingAs($this->userWith($role))->test('pages::households.edit', ['household' => $this->household])
                ->set('contributorsMayDelete', true)
                ->call('updateHousehold')
                ->assertForbidden();
        }

        $this->assertFalse(app(ContributorRole::class)->mayDelete($this->household));
    }

    public function test_a_contributor_only_reads_the_household_details(): void
    {
        app(ContributorRole::class)->allowDelete($this->household, true);

        Livewire::actingAs($this->userWith(HouseholdRole::Contributor))->test('pages::households.edit', ['household' => $this->household])
            ->assertSeeHtml('data-test="household-contributors-may-delete-value"')
            ->assertDontSeeHtml('data-test="household-contributors-may-delete"');
    }

    public function test_a_contributor_cannot_manage_members_categories_or_payment_methods(): void
    {
        $contributor = $this->userWith(HouseholdRole::Contributor);

        foreach (['update', 'manageMembers', 'manageCategories', 'managePaymentMethods', 'exportWhole'] as $ability) {
            $this->assertFalse(Gate::forUser($contributor)->allows($ability, $this->household), $ability);
        }

        $this->assertTrue(Gate::forUser($contributor)->allows('view', $this->household));
        $this->assertTrue(Gate::forUser($contributor)->allows('export', $this->household));
    }

    public function test_a_contributor_cannot_use_the_member_pages_to_change_roles(): void
    {
        $contributor = $this->userWith(HouseholdRole::Contributor);
        $viewer = $this->userWith(HouseholdRole::Viewer);

        Livewire::actingAs($contributor)->test('pages::households.members', ['household' => $this->household])
            ->call('edit', $this->memberOf($viewer)->id)->assertForbidden();

        Livewire::actingAs($contributor)->test('household-invites', ['household' => $this->household])->assertForbidden();

        $this->assertSame(HouseholdRole::Viewer, $viewer->fresh()->householdRole($this->household));
    }
}
