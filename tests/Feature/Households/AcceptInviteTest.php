<?php

namespace Tests\Feature\Households;

use App\Actions\Households\AcceptInvite;
use App\Actions\Households\CreatedInvite;
use App\Actions\Households\CreateInvite;
use App\Actions\Households\RemoveMember;
use App\Enums\HouseholdRole;
use App\Exceptions\InviteException;
use App\Exceptions\MemberException;
use App\Models\Household;
use App\Models\Member;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The invited person joins through exactly one Member, with the chosen role, and cannot pick their own Member.
 */
class AcceptInviteTest extends TestCase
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

    private function invite(string $email = 'ada@example.com', HouseholdRole $role = HouseholdRole::Editor, ?Member $member = null): CreatedInvite
    {
        return app(CreateInvite::class)->handle($this->household, $this->owner, $email, $role, $member);
    }

    private function accept(CreatedInvite $created, User $user, ?string $nickname = null): Member
    {
        return app(AcceptInvite::class)->handle($created->token, $user, $nickname);
    }

    private function ada(array $attributes = []): User
    {
        return User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com', ...$attributes]);
    }

    private function assertRefused(string $reason, Closure $attempt): void
    {
        $members = Member::count();

        try {
            $attempt();
            $this->fail('The Invite should have been refused.');
        } catch (InviteException $exception) {
            $this->assertSame($reason, $exception->reason);
            $this->assertSame($members, Member::count(), 'A refused Invite must not add a Member.');
        }
    }

    public function test_the_person_joins_through_a_new_member_carrying_their_name_with_the_chosen_role(): void
    {
        $created = $this->invite(role: HouseholdRole::Editor);
        $ada = $this->ada();

        $member = $this->accept($created, $ada);

        $this->assertSame('Ada', $member->name);
        $this->assertTrue($member->user->is($ada));
        $this->assertTrue($member->household->is($this->household));
        $this->assertSame(HouseholdRole::Editor, $ada->householdRole($this->household));
        $this->assertSame(1, $ada->members()->count());
    }

    public function test_they_can_be_made_an_owner(): void
    {
        $ada = $this->ada();

        $this->accept($this->invite(role: HouseholdRole::Owner), $ada);

        $this->assertSame(HouseholdRole::Owner, $ada->householdRole($this->household));
    }

    public function test_the_person_becomes_the_unlinked_member_the_owner_chose_and_it_is_left_as_it_was(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin', 'nickname' => 'Rob']);
        $created = $this->invite(role: HouseholdRole::Viewer, member: $robin);
        $ada = $this->ada();
        $before = $this->household->members()->count();

        $member = $this->accept($created, $ada);

        $this->assertTrue($member->is($robin));
        $this->assertSame($ada->id, $robin->fresh()->user_id);
        $this->assertSame('Robin', $robin->fresh()->name);
        $this->assertSame('Rob', $robin->fresh()->nickname);
        $this->assertSame($before, $this->household->members()->count());
        $this->assertSame(HouseholdRole::Viewer, $ada->householdRole($this->household));
    }

    public function test_the_household_becomes_their_current_one(): void
    {
        $ada = $this->ada();
        $elsewhere = Household::factory()->withUser($ada)->create();
        $this->assertTrue($ada->isCurrentHousehold($elsewhere));

        $this->accept($this->invite(), $ada);

        $this->assertTrue($ada->fresh()->isCurrentHousehold($this->household));
    }

    public function test_an_invite_can_be_used_once(): void
    {
        $created = $this->invite();
        $ada = $this->ada();
        $this->accept($created, $ada);

        $this->assertNotNull($created->invite->fresh()->accepted_at);
        $this->assertRefused(InviteException::UNUSABLE, fn () => $this->accept($created, $ada));
    }

    public function test_an_expired_invite_is_refused(): void
    {
        $created = $this->invite();

        $this->travel(8)->days();

        $this->assertRefused(InviteException::UNUSABLE, fn () => $this->accept($created, $this->ada()));
    }

    public function test_an_invite_still_works_on_its_last_day(): void
    {
        $created = $this->invite();

        $this->travel(6)->days();

        $this->assertInstanceOf(Member::class, $this->accept($created, $this->ada()));
    }

    public function test_a_revoked_invite_is_refused(): void
    {
        $created = $this->invite();
        $created->invite->update(['revoked_at' => now()]);

        $this->assertRefused(InviteException::UNUSABLE, fn () => $this->accept($created, $this->ada()));
    }

    public function test_a_link_nobody_made_is_refused_the_same_way(): void
    {
        $this->assertRefused(InviteException::UNUSABLE, fn () => app(AcceptInvite::class)->handle('not-a-token', $this->ada()));
    }

    public function test_only_the_invited_address_can_accept_whatever_the_case(): void
    {
        $created = $this->invite('ada@example.com');

        $this->assertRefused(InviteException::EMAIL_MISMATCH, fn () => $this->accept($created, $this->ada(['email' => 'someone.else@example.com'])));

        $this->assertInstanceOf(Member::class, $this->accept($created, $this->ada(['email' => 'ADA@Example.com'])));
    }

    public function test_the_address_must_be_verified(): void
    {
        $created = $this->invite();

        $this->assertRefused(InviteException::UNVERIFIED, fn () => $this->accept($created, $this->ada(['email_verified_at' => null])));

        $this->assertTrue($created->invite->fresh()->isPending());
    }

    public function test_someone_who_already_belongs_to_the_household_is_refused(): void
    {
        $created = $this->invite('olivia@example.com');
        $this->owner->forceFill(['email' => 'olivia@example.com'])->save();

        $this->assertRefused(InviteException::ALREADY_JOINED, fn () => $this->accept($created, $this->owner));
    }

    public function test_a_taken_label_asks_for_a_nickname_and_leaves_the_invite_waiting(): void
    {
        $this->household->members()->create(['name' => 'Ada']);
        $created = $this->invite();
        $ada = $this->ada();

        try {
            $this->accept($created, $ada);
            $this->fail('The label should have been refused.');
        } catch (MemberException $exception) {
            $this->assertSame(MemberException::LABEL_TAKEN, $exception->reason);
        }

        $this->assertTrue($created->invite->fresh()->isPending());
        $this->assertSame(0, $ada->members()->count());

        $member = $this->accept($created, $ada, 'Ada K');

        $this->assertSame('Ada K', $member->label());
        $this->assertSame('Ada', $member->name);
        $this->assertSame(HouseholdRole::Editor, $ada->householdRole($this->household));
    }

    public function test_a_chosen_member_who_was_removed_leaves_nothing_to_accept(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin']);
        $created = $this->invite(member: $robin);

        app(RemoveMember::class)->handle($robin);

        $this->assertRefused(InviteException::UNUSABLE, fn () => $this->accept($created, $this->ada()));
    }

    public function test_a_chosen_member_who_has_a_user_by_now_is_refused(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin']);
        $created = $this->invite(member: $robin);
        $robin->update(['user_id' => User::factory()->create()->id]);

        $this->assertRefused(InviteException::UNUSABLE, fn () => $this->accept($created, $this->ada()));
    }
}
