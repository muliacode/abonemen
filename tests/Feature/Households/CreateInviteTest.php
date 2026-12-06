<?php

namespace Tests\Feature\Households;

use App\Actions\Households\AddUserToHousehold;
use App\Actions\Households\CreateInvite;
use App\Enums\HouseholdRole;
use App\Exceptions\InviteException;
use App\Models\Household;
use App\Models\Invite;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An Owner invites one email address, choosing the role and the Member the person becomes.
 */
class CreateInviteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->household = Household::factory()->withUser($this->owner, HouseholdRole::Owner)->create();
    }

    private function create(string $email = 'ada@example.com', HouseholdRole $role = HouseholdRole::Editor, ?int $memberId = null)
    {
        return app(CreateInvite::class)->handle($this->household, $this->owner, $email, $role, $memberId === null ? null : $this->household->members()->findOrFail($memberId));
    }

    public function test_an_invite_is_a_single_use_link_that_expires_in_seven_days(): void
    {
        $this->travelTo(now()->startOfSecond());

        $created = $this->create('Ada@Example.com', HouseholdRole::Editor);

        $invite = $created->invite->fresh();
        $this->assertSame('ada@example.com', $invite->email);
        $this->assertSame(HouseholdRole::Editor, $invite->role);
        $this->assertTrue($invite->household->is($this->household));
        $this->assertNull($invite->member_id);
        $this->assertTrue($invite->expires_at->equalTo(now()->addDays(7)));
        $this->assertTrue($invite->isPending());
        $this->assertSame($invite->id, Invite::findByToken($created->token)?->id);
    }

    public function test_only_a_hash_of_the_link_and_a_protected_email_are_stored(): void
    {
        $created = $this->create('ada@example.com');

        $row = DB::table('invites')->first();

        $this->assertStringNotContainsString($created->token, json_encode($row));
        $this->assertStringNotContainsString('ada@example.com', json_encode($row));
        $this->assertStringContainsString($created->token, $created->url());
    }

    public function test_an_invite_can_target_an_unlinked_member(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin']);

        $created = $this->create('robin@example.com', HouseholdRole::Viewer, $robin->id);

        $this->assertSame($robin->id, $created->invite->member_id);
    }

    public function test_the_inviter_is_remembered_by_their_member(): void
    {
        $created = $this->create();

        $this->assertTrue($created->invite->invitedBy->user->is($this->owner));
    }

    public function test_an_address_that_already_belongs_to_a_member_here_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'Sam@Example.com']);
        app(AddUserToHousehold::class)->handle($this->household, $user, HouseholdRole::Viewer);

        $this->assertRefused(InviteException::ALREADY_MEMBER, fn () => $this->create('sam@example.com'));
    }

    public function test_an_address_with_an_account_in_another_household_is_fine(): void
    {
        $user = User::factory()->create(['email' => 'sam@example.com']);
        Household::factory()->withUser($user)->create();

        $created = $this->create('sam@example.com');

        $this->assertTrue($created->invite->isPending());
    }

    public function test_a_second_pending_invite_for_the_same_address_is_refused(): void
    {
        $this->create('ada@example.com');

        $this->assertRefused(InviteException::ALREADY_INVITED, fn () => $this->create(' ADA@example.com '));
    }

    public function test_an_address_can_be_invited_again_once_the_earlier_invite_is_no_longer_pending(): void
    {
        $first = $this->create('ada@example.com');
        $first->invite->update(['revoked_at' => now()]);

        $this->assertTrue($this->create('ada@example.com')->invite->isPending());
    }

    public function test_the_same_address_can_be_invited_to_another_household(): void
    {
        $this->create('ada@example.com');
        $other = User::factory()->create();
        $otherHousehold = Household::factory()->withUser($other)->create();

        $created = app(CreateInvite::class)->handle($otherHousehold, $other, 'ada@example.com', HouseholdRole::Viewer);

        $this->assertTrue($created->invite->isPending());
    }

    public function test_a_member_with_a_pending_invite_cannot_be_given_another(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin']);
        $this->create('robin@example.com', HouseholdRole::Viewer, $robin->id);

        $this->assertRefused(InviteException::MEMBER_TAKEN, fn () => $this->create('other@example.com', HouseholdRole::Viewer, $robin->id));
    }

    public function test_a_member_that_already_has_a_user_cannot_be_the_target(): void
    {
        $ownerMember = $this->household->members()->where('user_id', $this->owner->id)->firstOrFail();

        $this->assertRefused(InviteException::MEMBER_LINKED, fn () => $this->create('ada@example.com', HouseholdRole::Viewer, $ownerMember->id));
    }

    public function test_a_member_of_another_household_cannot_be_the_target(): void
    {
        $stranger = Household::factory()->create()->members()->create(['name' => 'Robin']);

        $this->assertRefused(InviteException::MEMBER_UNKNOWN, fn () => app(CreateInvite::class)->handle($this->household, $this->owner, 'ada@example.com', HouseholdRole::Viewer, $stranger));
    }

    public function test_nothing_is_stored_when_an_invite_is_refused(): void
    {
        $this->create('ada@example.com');

        try {
            $this->create('ada@example.com');
        } catch (InviteException) {
        }

        $this->assertSame(1, Invite::count());
    }

    private function assertRefused(string $reason, Closure $attempt): void
    {
        try {
            $attempt();
            $this->fail('The Invite should have been refused.');
        } catch (InviteException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }
}
