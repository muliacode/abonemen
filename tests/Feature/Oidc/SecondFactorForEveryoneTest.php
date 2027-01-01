<?php

namespace Tests\Feature\Oidc;

use App\Http\Controllers\OidcController;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\FakesOidcProvider;
use Tests\TestCase;

/**
 * An Instance Admin can require a second factor for everyone (ADR 0028): whoever has none is sent to set one up before they
 * reach anything else. A passkey counts, the provider's sign-in counts only when it is trusted, and an Instance Admin is never
 * exempt.
 */
class SecondFactorForEveryoneTest extends TestCase
{
    use FakesOidcProvider, RefreshDatabase;

    private function require(): void
    {
        app(PlatformSettings::class)->setRequireSecondFactorForEveryone(true);
    }

    private function dashboardOf(User $user): string
    {
        return route('dashboard', ['current_household' => $user->households()->first()->ulid]);
    }

    public function test_it_is_off_until_an_instance_admin_turns_it_on(): void
    {
        $user = User::factory()->withHousehold()->create();

        $this->assertFalse(app(PlatformSettings::class)->requireSecondFactorForEveryone());
        $this->actingAs($user)->get($this->dashboardOf($user))->assertOk();
    }

    public function test_a_user_without_a_second_factor_is_sent_to_set_one_up_before_anything_else(): void
    {
        $this->require();
        $user = User::factory()->withHousehold()->create();

        $this->actingAs($user);

        foreach ([$this->dashboardOf($user), route('households.index'), route('profile.edit'), route('appearance.edit'), route('home')] as $page) {
            if ($page === route('home')) {
                continue; // The welcome page is not behind sign-in.
            }

            $this->get($page)->assertRedirect(route('security.edit'));
        }
    }

    public function test_the_security_page_is_open_and_says_why(): void
    {
        $this->require();
        $user = User::factory()->withHousehold()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertSee('data-test="second-factor-required"', false);
    }

    public function test_signing_in_with_a_password_lands_on_the_setup_flow_on_the_next_step(): void
    {
        $this->require();
        $user = User::factory()->withHousehold()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();

        $this->get($this->dashboardOf($user))->assertRedirect(route('security.edit'));
    }

    public function test_two_factor_authentication_lets_a_user_through(): void
    {
        $this->require();
        $user = User::factory()->withTwoFactor()->withHousehold()->create();

        $this->actingAs($user)->get($this->dashboardOf($user))->assertOk();
    }

    public function test_a_passkey_counts_as_a_second_factor(): void
    {
        $this->require();
        $user = User::factory()->withHousehold()->create();
        $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Phone', 'credential_id' => 'xyz', 'credential' => []]);

        $this->actingAs($user)->get($this->dashboardOf($user))->assertOk();
    }

    public function test_only_what_setting_one_up_needs_stays_open(): void
    {
        $this->require();
        $user = User::factory()->withHousehold()->create();
        $this->actingAs($user);

        $this->get(route('password.confirm'))->assertOk();
        $this->get(route('verification.notice'))->assertRedirect(); // Already verified: on to the next step, not back to Security.
        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_a_user_who_cannot_yet_verify_their_address_can_still_reach_the_verification_page(): void
    {
        $this->require();
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(route('verification.notice'))->assertOk();
    }

    public function test_the_second_factor_setup_requests_stay_open(): void
    {
        $this->require();
        $user = User::factory()->withHousehold()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('two-factor.enable'))
            ->assertRedirect(); // Fortify answers with its own redirect back, not with ours to Security.

        $this->assertNotNull($user->fresh()->two_factor_secret, 'Two-factor authentication could be started.');
    }

    public function test_an_admin_who_has_none_is_gated_too(): void
    {
        $this->require();
        app(PlatformSettings::class)->setRequireSecondFactor(false);
        $admin = User::factory()->withHousehold()->create(['is_instance_admin' => true]);

        $this->actingAs($admin)->get($this->dashboardOf($admin))->assertRedirect(route('security.edit'));
    }

    public function test_the_page_a_user_left_open_stops_working_when_the_requirement_is_switched_on(): void
    {
        $user = User::factory()->withHousehold()->create();
        $html = $this->actingAs($user)->get(route('language.edit'))->assertOk()->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])->map(fn (string $encoded) => html_entity_decode($encoded))
            ->first(fn (string $snapshot) => (json_decode($snapshot, true)['memo']['name'] ?? null) === 'pages::settings.language');

        $save = fn (string $locale) => $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => ['locale' => $locale],
            'calls' => [['path' => '', 'method' => 'updateLanguage', 'params' => []]],
        ]]], ['X-Livewire' => 'true']);

        // Control: while nothing is required, the open page works.
        $save('fr')->assertOk();
        $this->assertSame('fr', $user->fresh()->locale?->value);

        $this->require();
        // A real request is a process of its own; here Livewire remembers the route it checked for the last one.
        \Livewire\trigger('flush-state');
        $save('de');

        $this->assertSame('fr', $user->fresh()->locale?->value, 'The action did not run.');
    }

    public function test_the_security_page_keeps_working_for_the_user_who_is_setting_one_up(): void
    {
        $user = User::factory()->withHousehold()->create();
        $this->require();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test('pages::settings.security')->assertOk();
    }

    // The provider's sign-in

    public function test_a_sign_in_through_the_provider_does_not_count_unless_the_provider_is_trusted(): void
    {
        $this->setUpOidcProvider();
        $this->require();
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
        $this->get($this->dashboardOf($user))->assertRedirect(route('security.edit'));
    }

    public function test_a_sign_in_through_a_trusted_provider_counts(): void
    {
        $this->setUpOidcProvider();
        $this->require();
        app(PlatformSettings::class)->setTrustProviderLogin(true);
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $this->get($this->dashboardOf($user))->assertOk();
    }

    public function test_trust_is_read_now_so_unticking_it_takes_hold_at_once(): void
    {
        $this->setUpOidcProvider();
        $this->require();
        app(PlatformSettings::class)->setTrustProviderLogin(true);
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $this->signInThroughProvider();

        app(PlatformSettings::class)->setTrustProviderLogin(false);

        $this->get($this->dashboardOf($user))->assertRedirect(route('security.edit'));
    }

    public function test_trust_never_counts_for_an_instance_admin(): void
    {
        $this->require();
        app(PlatformSettings::class)->setTrustProviderLogin(true);
        app(PlatformSettings::class)->setRequireSecondFactor(false);
        $admin = User::factory()->withHousehold()->create(['is_instance_admin' => true]);

        $this->actingAs($admin)->withSession([OidcController::SIGNED_IN_BY_PROVIDER => true])
            ->get($this->dashboardOf($admin))
            ->assertRedirect(route('security.edit'));
    }

    public function test_a_trusted_sign_in_does_not_outlast_a_password_session(): void
    {
        $this->require();
        app(PlatformSettings::class)->setTrustProviderLogin(true);
        $user = User::factory()->withHousehold()->create();

        // Signed in with a password: no mark, so the trust has nothing to apply to.
        $this->actingAs($user)->get($this->dashboardOf($user))->assertRedirect(route('security.edit'));
    }

    // The switch

    public function test_the_general_page_saves_the_switch(): void
    {
        $this->actingAs(User::factory()->instanceAdmin()->create());

        Livewire::test('pages::admin.general')
            ->assertSet('requireSecondFactorForEveryone', false)
            ->set('requireSecondFactorForEveryone', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(app(PlatformSettings::class)->requireSecondFactorForEveryone());
    }
}
