<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The Subscription abilities only delegate to the scopes of the existing permissions, so a role such as the Contributor
 * (own Subscriptions only) works without any change here.
 */
class SubscriptionPermissionsTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    public function test_an_owner_and_an_editor_do_everything(): void
    {
        $subscription = $this->subscription();

        foreach ([HouseholdRole::Owner, HouseholdRole::Editor] as $role) {
            $user = $this->userWith($role);

            $this->assertTrue(Gate::forUser($user)->allows('viewAny', [Subscription::class, $this->household]));
            $this->assertTrue(Gate::forUser($user)->allows('view', $subscription));
            $this->assertTrue(Gate::forUser($user)->allows('create', [Subscription::class, $this->household]));
            $this->assertTrue(Gate::forUser($user)->allows('update', $subscription));
            $this->assertTrue(Gate::forUser($user)->allows('delete', $subscription));
            $this->assertTrue(Gate::forUser($user)->allows('changeLifecycle', $subscription));
            $this->assertTrue(Gate::forUser($user)->allows('copy', $subscription));
            $this->assertTrue(Gate::forUser($user)->allows('assignHolder', [Subscription::class, $this->household]));
        }
    }

    public function test_a_viewer_only_reads(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $subscription = $this->subscription();

        $this->assertTrue(Gate::forUser($viewer)->allows('viewAny', [Subscription::class, $this->household]));
        $this->assertTrue(Gate::forUser($viewer)->allows('view', $subscription));
        $this->assertFalse(Gate::forUser($viewer)->allows('create', [Subscription::class, $this->household]));
        $this->assertFalse(Gate::forUser($viewer)->allows('update', $subscription));
        $this->assertFalse(Gate::forUser($viewer)->allows('delete', $subscription));
        $this->assertFalse(Gate::forUser($viewer)->allows('changeLifecycle', $subscription));
        $this->assertFalse(Gate::forUser($viewer)->allows('copy', $subscription));
        $this->assertFalse(Gate::forUser($viewer)->allows('assignHolder', [Subscription::class, $this->household]));
    }

    public function test_someone_outside_the_household_can_do_nothing(): void
    {
        $stranger = $this->userWith(HouseholdRole::Owner, Household::factory()->create());
        $subscription = $this->subscription();

        foreach (['view', 'update', 'delete', 'changeLifecycle', 'copy'] as $ability) {
            $this->assertFalse(Gate::forUser($stranger)->allows($ability, $subscription), $ability);
        }

        $this->assertFalse(Gate::forUser($stranger)->allows('viewAny', [Subscription::class, $this->household]));
        $this->assertFalse(Gate::forUser($stranger)->allows('create', [Subscription::class, $this->household]));
    }

    public function test_a_role_limited_to_own_subscriptions_manages_only_those_and_cannot_reassign(): void
    {
        $contributor = $this->userWithOwnScopeRole();
        $own = $this->subscription(['holder_id' => $this->memberOf($contributor)->id]);
        $others = $this->subscription();

        $this->assertTrue(Gate::forUser($contributor)->allows('create', [Subscription::class, $this->household]));
        $this->assertTrue(Gate::forUser($contributor)->allows('update', $own));
        // Deleting is a permission of its own, which a role holding only "write, own" does not have.
        $this->assertFalse(Gate::forUser($contributor)->allows('delete', $own));
        $this->assertTrue(Gate::forUser($contributor)->allows('changeLifecycle', $own));
        $this->assertFalse(Gate::forUser($contributor)->allows('changeLifecycle', $others));
        $this->assertFalse(Gate::forUser($contributor)->allows('update', $others));
        $this->assertFalse(Gate::forUser($contributor)->allows('delete', $others));
        $this->assertFalse(Gate::forUser($contributor)->allows('assignHolder', [Subscription::class, $this->household]));
    }

    public function test_a_role_that_reads_only_own_subscriptions_sees_only_those(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'self-only', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo(Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Own), 'web'));
        $user->assignHouseholdRole($this->household, 'self-only');

        $own = $this->subscription(['holder_id' => $this->memberOf($user)->id]);
        $others = $this->subscription();

        $this->assertSame([$own->id], Subscription::query()->readableBy($user, $this->household)->pluck('id')->all());
        $this->assertTrue(Gate::forUser($user)->allows('view', $own));
        $this->assertFalse(Gate::forUser($user)->allows('view', $others));
    }

    public function test_a_role_without_any_read_permission_sees_nothing(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $this->subscription();

        $this->assertSame(0, Subscription::query()->readableBy($user, $this->household)->count());
        $this->assertFalse(Gate::forUser($user)->allows('viewAny', [Subscription::class, $this->household]));
    }

    private function userWithOwnScopeRole(): User
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);

        $role = Role::create(['name' => 'contributor', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo([
            Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Visible), 'web'),
            Permission::findOrCreate(HouseholdPermission::WriteData->named(PermissionScope::Own), 'web'),
        ]);
        $user->assignHouseholdRole($this->household, 'contributor');

        return $user->fresh();
    }
}
