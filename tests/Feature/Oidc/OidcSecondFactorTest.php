<?php

namespace Tests\Feature\Oidc;

use App\Http\Controllers\OidcController;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesOidcProvider;
use Tests\TestCase;

/**
 * What a sign-in through the provider is worth as a second factor (ADR 0028): nothing for an Instance Admin, whose section still
 * asks for their own, and nothing for anyone who has set one up, unless the Instance Admin trusts the provider's own.
 */
class OidcSecondFactorTest extends TestCase
{
    use FakesOidcProvider, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpOidcProvider();
    }

    private function admin(array $attributes = []): User
    {
        return User::factory()->instanceAdmin()->withHousehold()->create(['email' => 'pat@example.com'] + $attributes);
    }

    // An Instance Admin

    public function test_an_admin_with_two_factor_authentication_meets_its_challenge_and_is_not_signed_in_before_it(): void
    {
        $admin = $this->admin();

        $this->signInThroughProvider()->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
        $this->assertSame($admin->id, session('login.id'));

        // The challenge is the existing one: a recovery code signs them in.
        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])->assertRedirect();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_passing_the_challenge_does_not_replace_the_password_the_section_asks_for(): void
    {
        $this->admin();
        $this->signInThroughProvider();
        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);

        $this->get(route('instance.users'))->assertRedirect(route('password.confirm'));
    }

    public function test_the_trust_box_never_exempts_an_admin(): void
    {
        app(PlatformSettings::class)->setTrustProviderLogin(true);
        $this->admin();

        $this->signInThroughProvider()->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
    }

    public function test_an_admin_who_got_in_through_the_provider_alone_is_turned_away_from_the_section_and_signed_out(): void
    {
        // A passkey cannot be asked for here, so an admin with only one gets in without a challenge, and the section refuses.
        $admin = User::factory()->withHousehold()->create(['email' => 'pat@example.com', 'is_instance_admin' => true]);
        $admin->passkeys()->forceCreate(['user_id' => $admin->id, 'name' => 'Laptop', 'credential_id' => 'abc', 'credential' => []]);

        $this->signInThroughProvider();
        $this->assertAuthenticatedAs($admin);

        $this->get(route('instance.users'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get(route('login'))->assertSee('needs your second factor');
    }

    public function test_the_section_turns_a_provider_session_away_even_when_the_password_is_confirmed(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->withSession([OidcController::SIGNED_IN_BY_PROVIDER => true, 'auth.password_confirmed_at' => time()])
            ->get(route('instance.users'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_the_admin_s_own_sign_in_is_unchanged(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->get(route('instance.users'))->assertOk();
    }

    public function test_an_instance_that_does_not_require_the_section_s_second_factor_does_not_sign_the_admin_out(): void
    {
        app(PlatformSettings::class)->setRequireSecondFactor(false);
        $admin = User::factory()->create(['is_instance_admin' => true]);

        $this->actingAs($admin)
            ->withSession([OidcController::SIGNED_IN_BY_PROVIDER => true, 'auth.password_confirmed_at' => time()])
            ->get(route('instance.users'))
            ->assertOk();
    }

    public function test_an_admin_is_not_pre_confirmed_for_the_password(): void
    {
        $admin = User::factory()->withHousehold()->create(['email' => 'pat@example.com', 'is_instance_admin' => true]);
        $admin->passkeys()->forceCreate(['user_id' => $admin->id, 'name' => 'Laptop', 'credential_id' => 'abc', 'credential' => []]);

        $this->signInThroughProvider();

        $this->assertNull(session('auth.password_confirmed_at'));
    }

    // Everyone else

    public function test_a_user_with_two_factor_authentication_meets_its_challenge(): void
    {
        $user = User::factory()->withTwoFactor()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider()->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
        $this->assertSame($user->id, session('login.id'));
    }

    public function test_a_user_with_two_factor_authentication_skips_it_only_when_the_provider_is_trusted(): void
    {
        app(PlatformSettings::class)->setTrustProviderLogin(true);
        $user = User::factory()->withTwoFactor()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_trusted_sign_in_does_not_confirm_the_password_of_someone_who_already_has_a_second_factor(): void
    {
        // The shortcut is for setting a first factor up. Someone who has one could otherwise switch it off, or add a passkey,
        // on the provider's word alone.
        app(PlatformSettings::class)->setTrustProviderLogin(true);
        User::factory()->withTwoFactor()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $this->assertAuthenticated();
        $this->assertNull(session('auth.password_confirmed_at'));
        $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    }

    public function test_a_sign_in_does_not_confirm_the_password_of_someone_who_has_a_passkey(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Phone', 'credential_id' => 'xyz', 'credential' => []]);

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('auth.password_confirmed_at'));
        $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    }

    public function test_a_user_without_a_second_factor_is_signed_in_and_marked_as_having_come_through_the_provider(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
        $this->assertTrue(session(OidcController::SIGNED_IN_BY_PROVIDER));
    }

    public function test_a_person_who_signed_in_through_the_provider_can_reach_security_to_set_up_a_second_factor_without_a_password(): void
    {
        // An account made through the provider has a password nobody knows. Without this it could never set one up.
        User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $this->signInThroughProvider();

        $this->get(route('security.edit'))->assertOk();
    }

    public function test_an_ordinary_password_sign_in_carries_no_mark(): void
    {
        User::factory()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->post(route('login.store'), ['email' => 'pat@example.com', 'password' => 'password']);

        $this->assertNull(session(OidcController::SIGNED_IN_BY_PROVIDER));
    }
}
