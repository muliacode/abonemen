<?php

namespace Tests\Feature\Households;

use App\Actions\Households\AcceptInvite;
use App\Actions\Households\AddUserToHousehold;
use App\Actions\Households\CreateInvite;
use App\Actions\Households\RemoveMember;
use App\Actions\Households\ReplaceInviteLink;
use App\Actions\Households\RevokeInvite;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Exceptions\InviteException;
use App\Models\Household;
use App\Models\Invite;
use App\Models\Member;
use App\Models\User;
use App\Support\Connections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * An Owner can withdraw an Invite or replace its link, and removing a Member withdraws the Invites aimed at it.
 */
class ManageInvitesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example'],
        ]);
        Mail::forgetMailers();

        $this->owner = User::factory()->create();
        $this->household = Household::factory()->withUser($this->owner, HouseholdRole::Owner)->create();
    }

    private function invite(string $email = 'ada@example.com')
    {
        return app(CreateInvite::class)->handle($this->household, $this->owner, $email, HouseholdRole::Editor);
    }

    private function ada(): User
    {
        return User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);
    }

    private function switchEmailOn(): void
    {
        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $this->household, $this->owner);
    }

    public function test_a_revoked_invite_can_no_longer_be_accepted(): void
    {
        $created = $this->invite();

        app(RevokeInvite::class)->handle($created->invite);

        $this->assertFalse($created->invite->fresh()->isPending());
        $this->expectException(InviteException::class);
        app(AcceptInvite::class)->handle($created->token, $this->ada());
    }

    public function test_a_revoked_address_can_be_invited_again(): void
    {
        $created = $this->invite();
        app(RevokeInvite::class)->handle($created->invite);

        $this->assertTrue($this->invite()->invite->isPending());
    }

    public function test_revoking_an_invite_that_was_already_used_changes_nothing(): void
    {
        $created = $this->invite();
        app(AcceptInvite::class)->handle($created->token, $this->ada());

        app(RevokeInvite::class)->handle($created->invite);

        $this->assertNull($created->invite->fresh()->revoked_at);
    }

    public function test_a_new_link_replaces_the_old_one_and_starts_the_seven_days_again(): void
    {
        $this->travelTo(now()->startOfSecond());
        $created = $this->invite();
        $this->travel(5)->days();

        $replaced = app(ReplaceInviteLink::class)->handle($created->invite);

        $this->assertNotSame($created->token, $replaced->token);
        $this->assertSame($created->invite->id, $replaced->invite->id);
        $this->assertTrue($replaced->invite->fresh()->expires_at->equalTo(now()->addDays(7)));
        $this->assertNull(Invite::findByToken($created->token));
        $this->assertSame($created->invite->id, Invite::findByToken($replaced->token)->id);
    }

    public function test_the_old_link_stops_working_and_the_new_one_joins(): void
    {
        $created = $this->invite();
        $replaced = app(ReplaceInviteLink::class)->handle($created->invite);
        $ada = $this->ada();

        try {
            app(AcceptInvite::class)->handle($created->token, $ada);
            $this->fail('The old link should have been refused.');
        } catch (InviteException $exception) {
            $this->assertSame(InviteException::UNUSABLE, $exception->reason);
        }

        $member = app(AcceptInvite::class)->handle($replaced->token, $ada);

        $this->assertTrue($member->user->is($ada));
    }

    public function test_a_new_link_is_emailed_again_while_email_is_on(): void
    {
        $this->switchEmailOn();
        $created = $this->invite();

        $replaced = app(ReplaceInviteLink::class)->handle($created->invite);

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertTrue($replaced->emailed);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString($replaced->url(), $messages->last()->getOriginalMessage()->getTextBody());
    }

    public function test_a_new_link_is_not_emailed_while_email_is_off(): void
    {
        $created = $this->invite();

        $replaced = app(ReplaceInviteLink::class)->handle($created->invite);

        $this->assertFalse($replaced->emailed);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_only_a_pending_invite_gets_a_new_link(): void
    {
        $revoked = $this->invite('one@example.com');
        app(RevokeInvite::class)->handle($revoked->invite);

        $expired = $this->invite('two@example.com');
        $expired->invite->update(['expires_at' => now()->subMinute()]);

        foreach ([$revoked, $expired] as $created) {
            try {
                app(ReplaceInviteLink::class)->handle($created->invite);
                $this->fail('There is nothing left to replace.');
            } catch (InviteException $exception) {
                $this->assertSame(InviteException::UNUSABLE, $exception->reason);
            }
        }
    }

    public function test_removing_a_member_withdraws_the_invites_aimed_at_it(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin']);
        app(CreateInvite::class)->handle($this->household, $this->owner, 'robin@example.com', HouseholdRole::Viewer, $robin);
        $this->assertSame(1, Invite::pending()->count());

        app(RemoveMember::class)->handle($robin);

        $this->assertSame(0, Invite::pending()->count());
    }

    public function test_an_invite_outlives_the_owner_who_made_it(): void
    {
        $second = User::factory()->create();
        app(AddUserToHousehold::class)->handle($this->household, $second, HouseholdRole::Owner);
        $created = app(CreateInvite::class)->handle($this->household, $second, 'ada@example.com', HouseholdRole::Viewer);

        app(RemoveMember::class)->handle($second->members()->firstOrFail());

        $invite = $created->invite->fresh();
        $this->assertTrue($invite->isPending());
        $this->assertNull($invite->invitedBy);
        $this->assertInstanceOf(Member::class, app(AcceptInvite::class)->handle($created->token, $this->ada()));
    }
}
