<?php

namespace Tests\Feature\Households;

use App\Actions\Households\CreatedInvite;
use App\Actions\Households\CreateInvite;
use App\Actions\Households\RevokeInvite;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * What the person holding an Invite link sees and can do: read who invited them, sign in or create an account for the
 * invited address, and join with one explicit click.
 */
class InviteLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Olivia Owner']);
        $this->household = Household::factory()->withUser($this->owner, HouseholdRole::Owner)->create(['name' => 'The Smiths']);
    }

    private function invite(string $email = 'ada@example.com', HouseholdRole $role = HouseholdRole::Editor, ?int $memberId = null): CreatedInvite
    {
        return app(CreateInvite::class)->handle($this->household, $this->owner, $email, $role, $memberId === null ? null : $this->household->members()->findOrFail($memberId));
    }

    private function details(array $overrides = []): array
    {
        return ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'password' => 'password', 'password_confirmation' => 'password', ...$overrides];
    }

    public function test_a_guest_sees_who_invited_them_to_what_and_can_sign_in_or_create_an_account(): void
    {
        $created = $this->invite();

        $this->get($created->url())
            ->assertOk()
            ->assertSee('The Smiths')
            ->assertSee('Olivia Owner')
            ->assertSee(__('Editor'))
            ->assertSee('ada@example.com')
            ->assertSee('data-test="invite-sign-in"', false)
            ->assertSee('data-test="invite-create-account"', false)
            ->assertDontSee('data-test="invite-join-button"', false);
    }

    public function test_the_pages_of_a_link_are_not_kept_and_do_not_pass_the_address_on(): void
    {
        $created = $this->invite();

        foreach ([$created->url(), route('invites.register', $created->token), url('invites/not-a-token')] as $url) {
            $this->get($url)
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public function test_a_guest_does_not_see_which_member_they_would_become(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin Rowan']);

        $this->get($this->invite(memberId: $robin->id)->url())->assertOk()->assertDontSee('Robin Rowan');
    }

    public function test_opening_the_link_remembers_it_so_signing_in_comes_back_here(): void
    {
        $created = $this->invite();
        User::factory()->create(['email' => 'ada@example.com']);

        $this->get($created->url());

        $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'password'])
            ->assertRedirect($created->url());
    }

    public function test_every_unusable_link_gets_the_same_answer(): void
    {
        $expired = $this->invite('expired@example.com');
        $this->travel(8)->days();
        $revoked = $this->invite('revoked@example.com');
        app(RevokeInvite::class)->handle($revoked->invite);

        $bodies = collect([$expired->url(), $revoked->url(), url('invites/not-a-token')])->map(function (string $url) {
            $response = $this->get($url)->assertNotFound()->assertSee(__("This invite can't be used. It may have expired, been used or been withdrawn. Ask the Owner for a new one."));

            return preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<input[^>]*name="_token"[^>]*>/', '', $response->getContent())));
        });

        $this->assertCount(1, $bodies->unique());
    }

    public function test_a_used_link_gets_that_answer_too(): void
    {
        $created = $this->invite();
        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->actingAs($ada)->post(route('invites.join', $created->token))->assertRedirect();

        $this->get($created->url())->assertNotFound()->assertSee(__("This invite can't be used. It may have expired, been used or been withdrawn. Ask the Owner for a new one."));
    }

    public function test_the_registration_form_for_an_invite_has_the_address_fixed_even_while_registration_is_closed(): void
    {
        $created = $this->invite('ada@example.com');

        $this->get(route('invites.register', $created->token))
            ->assertOk()
            ->assertSee('data-test="register-user-button"', false)
            ->assertSee('value="ada@example.com"', false)
            ->assertSee('readonly', false);
    }

    public function test_an_unusable_link_gets_no_registration_form(): void
    {
        $this->get(route('invites.register', 'not-a-token'))->assertNotFound()->assertDontSee('data-test="register-user-button"', false);
    }

    public function test_an_invited_person_can_create_an_account_while_registration_is_closed_but_only_for_the_invited_address(): void
    {
        $created = $this->invite('ada@example.com');

        $this->post(route('register.store'), $this->details(['email' => 'someone.else@example.com', 'invite' => $created->token]))
            ->assertSessionHasNoErrors();

        $user = User::whereEmail('ada@example.com')->sole();
        $this->assertSame(0, User::whereEmail('someone.else@example.com')->count());
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_new_account_has_no_household_of_its_own_and_is_not_verified(): void
    {
        $created = $this->invite();

        $this->post(route('register.store'), $this->details(['invite' => $created->token]));

        $user = User::whereEmail('ada@example.com')->sole();
        $this->assertSame(0, $user->members()->count());
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertSame(1, Household::count());
        $this->assertTrue($created->invite->fresh()->isPending());
    }

    public function test_after_registering_and_verifying_they_come_back_to_the_link(): void
    {
        $created = $this->invite();

        $this->get($created->url());
        $this->post(route('register.store'), $this->details(['invite' => $created->token]))->assertRedirect($created->url());

        // The browser follows that redirect, and the page asks an unverified person to verify and remembers the link again.
        $this->get($created->url())->assertSee(__('Verify your email address first, then come back to this link to join.'));

        $user = User::whereEmail('ada@example.com')->sole();
        $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

        $this->get($verificationUrl)->assertRedirect($created->url());
    }

    public function test_a_closed_instance_still_refuses_registration_with_a_link_that_cannot_be_used(): void
    {
        $this->post(route('register.store'), $this->details(['invite' => 'not-a-token']))->assertForbidden();

        $expired = $this->invite('late@example.com');
        $this->travel(8)->days();

        $this->post(route('register.store'), $this->details(['email' => 'late@example.com', 'invite' => $expired->token]))->assertForbidden();
        $this->assertSame(0, User::whereEmail('late@example.com')->count());
    }

    public function test_an_open_instance_still_gives_an_invited_person_no_starter_household(): void
    {
        $this->openRegistration();
        $created = $this->invite();

        $this->post(route('register.store'), $this->details(['invite' => $created->token]));

        $this->assertSame(0, User::whereEmail('ada@example.com')->sole()->members()->count());
    }

    public function test_an_address_that_already_has_an_account_cannot_register_again(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $created = $this->invite();

        $this->post(route('register.store'), $this->details(['invite' => $created->token]))->assertSessionHasErrors('email');
    }

    public function test_someone_who_is_not_verified_is_asked_to_verify_first_and_cannot_join(): void
    {
        $created = $this->invite();
        $ada = User::factory()->unverified()->create(['email' => 'ada@example.com']);

        $this->actingAs($ada)->get($created->url())
            ->assertOk()
            ->assertSee(__('Verify your email address first, then come back to this link to join.'))
            ->assertDontSee('data-test="invite-join-button"', false);

        $this->actingAs($ada)->post(route('invites.join', $created->token))->assertSessionHasErrors('invite');
        $this->assertSame(0, $ada->members()->count());
    }

    public function test_someone_signed_in_with_another_address_is_told_so_and_cannot_join(): void
    {
        $created = $this->invite();
        $other = User::factory()->create(['email' => 'other@example.com']);

        $this->actingAs($other)->get($created->url())
            ->assertOk()
            ->assertSee(__('This invite is for another email address. Sign in with the address it was sent to.'))
            ->assertDontSee('data-test="invite-join-button"', false);

        $this->actingAs($other)->post(route('invites.join', $created->token))->assertSessionHasErrors('invite');
        $this->assertSame(0, $other->members()->count());
    }

    public function test_the_right_person_sees_what_they_will_join_and_opening_the_link_joins_nothing(): void
    {
        $robin = $this->household->members()->create(['name' => 'Robin Rowan']);
        $created = $this->invite(role: HouseholdRole::Viewer, memberId: $robin->id);
        $ada = User::factory()->create(['email' => 'ada@example.com']);

        $this->actingAs($ada)->get($created->url())
            ->assertOk()
            ->assertSee('data-test="invite-join-button"', false)
            ->assertSee('Robin Rowan')
            ->assertSee(__('Viewer'))
            ->assertDontSee('data-test="invite-nickname"', false);

        $this->assertSame(0, $ada->members()->count());
        $this->assertTrue($created->invite->fresh()->isPending());
    }

    public function test_joining_makes_them_a_member_and_lands_them_on_the_households_subscriptions(): void
    {
        $created = $this->invite(role: HouseholdRole::Editor);
        $ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);

        $this->actingAs($ada)->post(route('invites.join', $created->token))
            ->assertRedirect(route('subscriptions.index', ['current_household' => $this->household->ulid]))
            ->assertSessionHas('confirmation');

        $this->assertSame(HouseholdRole::Editor, $ada->householdRole($this->household));
        $this->assertTrue($ada->fresh()->isCurrentHousehold($this->household));
        $this->assertNotNull($created->invite->fresh()->accepted_at);
    }

    public function test_a_taken_label_asks_for_a_nickname_then_joins_with_it(): void
    {
        $this->household->members()->create(['name' => 'Ada']);
        $created = $this->invite();
        $ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);

        $this->actingAs($ada)->post(route('invites.join', $created->token))->assertRedirect($created->url());

        $this->actingAs($ada)->get($created->url())
            ->assertSee('data-test="invite-nickname"', false)
            ->assertSee(__('Another Member here is already called :label. Give this Member a nickname to tell them apart.', ['label' => 'Ada']));
        $this->assertSame(0, $ada->members()->count());

        $this->actingAs($ada)->post(route('invites.join', $created->token), ['nickname' => 'Ada K'])
            ->assertRedirect(route('subscriptions.index', ['current_household' => $this->household->ulid]));

        $this->assertSame('Ada K', $ada->members()->sole()->label());
    }

    public function test_a_nickname_that_is_also_taken_is_asked_for_again(): void
    {
        $this->household->members()->create(['name' => 'Ada']);
        $this->household->members()->create(['name' => 'Ada K']);
        $created = $this->invite();
        $ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);

        $this->actingAs($ada)->post(route('invites.join', $created->token), ['nickname' => 'Ada K'])->assertRedirect($created->url());

        $this->actingAs($ada)->get($created->url())
            ->assertSee('data-test="invite-nickname"', false)
            ->assertSee(__('Another Member here is already called :label. Choose a different nickname.', ['label' => 'Ada K']));
        $this->assertSame(0, $ada->members()->count());
    }

    public function test_joining_needs_an_account_and_a_usable_link(): void
    {
        $created = $this->invite();

        $this->post(route('invites.join', $created->token))->assertRedirect(route('login'));

        $ada = User::factory()->create(['email' => 'ada@example.com']);
        $this->actingAs($ada)->post(route('invites.join', 'not-a-token'))->assertNotFound();
    }

    public function test_the_link_is_throttled(): void
    {
        RateLimiter::clear('invites');

        foreach (range(1, 10) as $attempt) {
            $this->get(url('invites/not-a-token'))->assertNotFound();
        }

        $this->get(url('invites/not-a-token'))->assertTooManyRequests();
    }
}
