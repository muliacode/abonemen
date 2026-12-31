<?php

namespace Tests\Feature\Export;

use App\Actions\Households\AddUserToHousehold;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Who may export what: every Member what they can read, only an Owner the whole Household, and nobody else anything.
 */
class ExportAccessTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->subscription(['name' => 'Netflix']);
    }

    private function download(?User $user, string $format = 'json', ?string $scope = null, ?Household $household = null)
    {
        $url = route('households.export.download', [$household ?? $this->household, $format]);

        return ($user ? $this->actingAs($user) : $this)->get($scope === null ? $url : $url.'?scope='.$scope);
    }

    public function test_every_member_exports_what_they_can_see_in_both_formats(): void
    {
        foreach ([HouseholdRole::Owner, HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $user = $this->userWith($role);

            $this->download($user, 'json')->assertOk();
            $this->download($user, 'csv')->assertOk();
            $this->download($user, 'json', 'visible')->assertOk();
        }
    }

    public function test_only_an_owner_exports_the_whole_household(): void
    {
        $this->download($this->owner, 'json', 'household')->assertOk();
        $this->download($this->owner, 'csv', 'household')->assertOk();

        foreach ([HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $user = $this->userWith($role);

            $this->download($user, 'json', 'household')->assertForbidden();
            $this->download($user, 'csv', 'household')->assertForbidden();
        }
    }

    public function test_someone_who_is_not_a_member_gets_nothing(): void
    {
        $stranger = User::factory()->create();
        $ownerElsewhere = $this->userWith(HouseholdRole::Owner, Household::factory()->create());

        foreach ([$stranger, $ownerElsewhere] as $user) {
            foreach (['json', 'csv'] as $format) {
                foreach ([null, 'visible', 'household'] as $scope) {
                    $this->download($user, $format, $scope)->assertForbidden();
                }
            }
        }
    }

    public function test_an_instance_admin_who_is_not_a_member_gets_nothing(): void
    {
        $admin = User::factory()->instanceAdmin()->create();

        foreach (['json', 'csv'] as $format) {
            foreach ([null, 'visible', 'household'] as $scope) {
                $this->download($admin, $format, $scope)->assertForbidden();
            }
        }
    }

    public function test_an_instance_admin_who_is_a_member_exports_like_any_member(): void
    {
        $admin = User::factory()->instanceAdmin()->create();
        app(AddUserToHousehold::class)->handle($this->household, $admin, HouseholdRole::Viewer);

        $this->download($admin)->assertOk();
        $this->download($admin, 'json', 'household')->assertForbidden();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->download(null)->assertRedirect(route('login'));
    }

    public function test_an_unknown_format_or_scope_is_not_found(): void
    {
        $this->download($this->owner, 'xml')->assertNotFound();
        $this->download($this->owner, 'json', 'everything')->assertNotFound();
    }

    public function test_a_scope_that_is_not_plain_text_is_not_found(): void
    {
        $url = route('households.export.download', [$this->household, 'json']);

        $this->actingAs($this->owner)->get($url.'?scope[]=household')->assertNotFound();
        $this->actingAs($this->owner)->get($url.'?scope[household]=1')->assertNotFound();
    }

    public function test_a_user_with_no_read_permission_cannot_export(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);

        $this->download($user)->assertForbidden();
    }
}
