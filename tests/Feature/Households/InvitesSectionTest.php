<?php

namespace Tests\Feature\Households;

use App\Actions\Households\AcceptInvite;
use App\Actions\Households\AddUserToHousehold;
use App\Actions\Households\CreateInvite;
use App\Actions\Households\RevokeInvite;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\Invite;
use App\Models\User;
use App\Support\Connections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An Owner invites people from the Members page: the link is shown once, pending Invites can be revoked or given a
 * new link, and nobody else sees any of it.
 */
class InvitesSectionTest extends TestCase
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

        $this->owner = User::factory()->create(['name' => 'Olive Owner']);
        $this->household = Household::factory()->withUser($this->owner, HouseholdRole::Owner)->create();
    }

    private function section(?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('household-invites', ['household' => $this->household]);
    }

    private function switchEmailOn(): void
    {
        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $this->household, $this->owner);
    }

    private function inviteAda(HouseholdRole $role = HouseholdRole::Editor): Testable
    {
        return $this->section()->set('email', 'ada@example.com')->set('role', $role->value)->call('invite');
    }

    public function test_an_owner_sees_the_section_on_the_members_page_and_nobody_else_does(): void
    {
        $this->actingAs($this->owner)->get(route('households.members', $this->household))
            ->assertOk()
            ->assertSeeLivewire('household-invites');

        foreach ([HouseholdRole::Editor, HouseholdRole::Viewer] as $role) {
            $user = User::factory()->create();
            app(AddUserToHousehold::class)->handle($this->household, $user, $role);

            $this->actingAs($user)->get(route('households.members', $this->household))
                ->assertOk()
                ->assertDontSeeLivewire('household-invites');
        }
    }

    public function test_only_an_owner_can_open_the_section_at_all(): void
    {
        $editor = User::factory()->create();
        app(AddUserToHousehold::class)->handle($this->household, $editor, HouseholdRole::Editor);

        $this->section($editor)->assertForbidden();
        $this->section(User::factory()->create())->assertForbidden();
    }

    public function test_an_owner_invites_an_address_with_a_role_and_gets_the_link_to_copy(): void
    {
        $section = $this->inviteAda(HouseholdRole::Viewer);

        $invite = Invite::sole();
        $this->assertSame('ada@example.com', $invite->email);
        $this->assertSame(HouseholdRole::Viewer, $invite->role);
        $this->assertNull($invite->member_id);

        $section->assertHasNoErrors()
            ->assertSet('email', '')
            ->assertSee('data-test="invite-link"', false)
            ->assertSeeHtml('value="'.route('invites.show', $this->linkToken($section)).'"');
    }

    public function test_the_link_is_shown_only_until_the_owner_moves_on(): void
    {
        $section = $this->inviteAda();
        $section->assertSee('data-test="invite-link"', false);

        $section->call('dismissLink')->assertDontSee('data-test="invite-link"', false);

        $this->assertDontSeeLinkInFreshSection();
    }

    public function test_a_fresh_page_never_shows_a_link_again(): void
    {
        $this->inviteAda();

        $this->assertDontSeeLinkInFreshSection();
    }

    private function assertDontSeeLinkInFreshSection(): void
    {
        $this->section()->assertDontSee('data-test="invite-link"', false)->assertSee('ada@example.com');
    }

    public function test_the_owner_is_told_the_email_went_out_when_it_did(): void
    {
        $this->switchEmailOn();

        $this->inviteAda()->assertSee(__('Invitation emailed to :email. The link is below in case you want to send it yourself.', ['email' => 'ada@example.com']));
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_the_owner_is_told_to_send_the_link_themselves_when_no_email_goes_out(): void
    {
        $this->inviteAda()->assertSee(__('No email was sent. Copy the link below and send it to :email yourself.', ['email' => 'ada@example.com']));
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_an_invite_can_make_the_person_an_existing_member_who_cannot_sign_in_yet(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin']);

        $this->section()->set('email', 'robin@example.com')->set('role', 'viewer')->set('memberId', (string) $robin->id)->call('invite')->assertHasNoErrors();

        $this->assertSame($robin->id, Invite::sole()->member_id);
    }

    public function test_only_members_nobody_signs_in_as_and_nobody_is_inviting_can_be_chosen(): void
    {
        $this->household->members()->create(['name' => 'Robin']);
        $targeted = $this->household->members()->create(['name' => 'Taken Tess']);
        app(CreateInvite::class)->handle($this->household, $this->owner, 'tess@example.com', HouseholdRole::Viewer, $targeted);

        $options = $this->optionsOf($this->section()->html());

        $this->assertSame(1, substr_count($options, 'Robin'));
        $this->assertSame(0, substr_count($options, 'Olive Owner'));
        $this->assertSame(0, substr_count($options, 'Taken Tess'));
    }

    /**
     * The text inside the Member picker, so that a name elsewhere on the page does not count.
     */
    private function optionsOf(string $html): string
    {
        preg_match('/<select[^>]*data-test="invite-member"[^>]*>(.*?)<\/select>/s', $html, $matches);

        return $matches[1] ?? '';
    }

    public function test_an_address_is_needed_and_must_look_like_one(): void
    {
        $this->section()->set('email', '')->call('invite')->assertHasErrors(['email' => 'required']);
        $this->section()->set('email', 'not-an-address')->call('invite')->assertHasErrors(['email' => 'email']);

        $this->assertSame(0, Invite::count());
    }

    public function test_a_role_outside_the_default_ones_is_refused(): void
    {
        $this->section()->set('email', 'ada@example.com')->set('role', 'superuser')->call('invite')->assertHasErrors('role');
    }

    public function test_an_address_that_already_belongs_to_a_member_is_refused_with_a_reason(): void
    {
        $this->section()->set('email', $this->owner->email)->call('invite')
            ->assertHasErrors('email')
            ->assertSee(__('That person is already a Member of this Household.'));

        $this->assertSame(0, Invite::count());
    }

    public function test_an_address_with_an_invite_waiting_is_refused_with_a_reason(): void
    {
        $this->inviteAda();

        $this->section()->set('email', 'ADA@example.com')->call('invite')
            ->assertHasErrors('email')
            ->assertSee(__('That address already has a pending Invite. Revoke it, or get a new link from it.'));

        $this->assertSame(1, Invite::count());
    }

    public function test_a_member_from_another_household_cannot_be_chosen(): void
    {
        $stranger = Household::factory()->create()->members()->create(['name' => 'Robin']);

        $this->section()->set('email', 'robin@example.com')->set('memberId', (string) $stranger->id)->call('invite')->assertHasErrors('memberId');

        $this->assertSame(0, Invite::count());
    }

    public function test_pending_invites_are_listed_with_their_role_member_and_last_day(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 6)->startOfDay());
        $robin = $this->household->members()->create(['name' => 'Robin']);
        app(CreateInvite::class)->handle($this->household, $this->owner, 'robin@example.com', HouseholdRole::Viewer, $robin);
        app(CreateInvite::class)->handle($this->household, $this->owner, 'new@example.com', HouseholdRole::Editor);

        $this->section()
            ->assertSee('robin@example.com')
            ->assertSee('new@example.com')
            ->assertSee('Robin')
            ->assertSee(__('Viewer'))
            ->assertSee('13 December 2026');
    }

    public function test_invites_that_are_no_longer_pending_are_not_listed(): void
    {
        $revoked = app(CreateInvite::class)->handle($this->household, $this->owner, 'revoked@example.com', HouseholdRole::Viewer);
        app(RevokeInvite::class)->handle($revoked->invite);
        $used = app(CreateInvite::class)->handle($this->household, $this->owner, 'used@example.com', HouseholdRole::Viewer);
        app(AcceptInvite::class)->handle($used->token, User::factory()->create(['email' => 'used@example.com']));
        app(CreateInvite::class)->handle($this->household, $this->owner, 'expired@example.com', HouseholdRole::Viewer);
        $this->travel(8)->days();

        $this->section()->assertDontSee('revoked@example.com')->assertDontSee('used@example.com')->assertDontSee('expired@example.com');
    }

    public function test_another_households_invites_are_never_listed(): void
    {
        $other = User::factory()->create();
        $otherHousehold = Household::factory()->withUser($other)->create();
        app(CreateInvite::class)->handle($otherHousehold, $other, 'elsewhere@example.com', HouseholdRole::Viewer);

        $this->section()->assertDontSee('elsewhere@example.com');
    }

    public function test_revoking_withdraws_the_invite_and_its_link(): void
    {
        $created = app(CreateInvite::class)->handle($this->household, $this->owner, 'ada@example.com', HouseholdRole::Editor);

        $this->section()->assertSee('data-test="invite-row"', false)
            ->call('revoke', $created->invite->id)
            ->assertDontSee('data-test="invite-row"', false)
            ->assertSee(__('Invite for :email withdrawn.', ['email' => 'ada@example.com']));

        $this->assertNull(Invite::pending()->first());
        $this->get($created->url())->assertNotFound();
    }

    public function test_an_invite_of_another_household_cannot_be_revoked_or_renewed(): void
    {
        $other = User::factory()->create();
        $otherHousehold = Household::factory()->withUser($other)->create();
        $foreign = app(CreateInvite::class)->handle($otherHousehold, $other, 'elsewhere@example.com', HouseholdRole::Viewer);

        foreach (['revoke', 'newLink'] as $action) {
            $this->section()->call($action, $foreign->invite->id)->assertNotFound();
        }

        $this->assertTrue($foreign->invite->fresh()->isPending());
        $this->assertSame($foreign->invite->id, Invite::findByToken($foreign->token)->id);
    }

    public function test_a_new_link_replaces_the_old_one_and_is_shown_once(): void
    {
        $created = app(CreateInvite::class)->handle($this->household, $this->owner, 'ada@example.com', HouseholdRole::Editor);

        $section = $this->section()->call('newLink', $created->invite->id)->assertSee('data-test="invite-link"', false);

        $this->get($created->url())->assertNotFound();
        $this->get(route('invites.show', $this->linkToken($section)))->assertOk();
    }

    public function test_an_editor_who_somehow_calls_an_action_is_refused(): void
    {
        $editor = User::factory()->create();
        app(AddUserToHousehold::class)->handle($this->household, $editor, HouseholdRole::Editor);
        $created = app(CreateInvite::class)->handle($this->household, $this->owner, 'ada@example.com', HouseholdRole::Editor);

        // Livewire mounts the section for the Owner, then the Editor tries to drive it.
        $this->section($editor)->assertForbidden();
        $this->assertTrue($created->invite->fresh()->isPending());
    }

    public function test_removing_a_member_on_the_page_tells_the_section_to_refresh(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin']);

        Livewire::actingAs($this->owner)->test('pages::households.members', ['household' => $this->household])
            ->call('confirmRemove', $robin->id)
            ->call('remove')
            ->assertDispatched('member-saved');
    }

    /**
     * The token in the link the section is showing.
     */
    private function linkToken(Testable $section): string
    {
        preg_match('#/invites/([A-Za-z0-9]+)"#', $section->html(), $matches);

        return $matches[1];
    }
}
