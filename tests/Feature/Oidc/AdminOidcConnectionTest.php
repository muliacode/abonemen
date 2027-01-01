<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\FakesOidcProvider;
use Tests\TestCase;

/**
 * The Connections page holds the OIDC provider: one, off by default, its client secret protected with the platform key, and turned
 * on only after the provider has been asked once and answered as a provider must (ADR 0028).
 */
class AdminOidcConnectionTest extends TestCase
{
    use FakesOidcProvider, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->instanceAdmin()->create());
    }

    /**
     * The page with the provider's fields filled in the way an Instance Admin types them.
     */
    private function filledIn(?string $issuer = null, string $secret = 'shh-its-a-secret'): Testable
    {
        return Livewire::test('pages::admin.connections')
            ->set('oidcName', 'Home login')
            ->set('oidcIssuer', $issuer ?? $this->issuer)
            ->set('oidcClientId', $this->clientId)
            ->set('oidcClientSecret', $secret);
    }

    public function test_it_is_listed_as_a_connection_and_is_off_on_a_new_instance(): void
    {
        Livewire::test('pages::admin.connections')
            ->assertSee('Sign in through your provider')
            ->assertSet('oidcOn', false)
            ->assertSet('oidcConfigured', false)
            ->assertSeeHtml('data-test="connection-oidc"')
            ->assertDontSeeHtml('data-test="oidc-on-button"');

        $this->assertFalse(app(PlatformSettings::class)->oidcIsOn());
    }

    public function test_the_page_says_where_to_register_the_redirect_address(): void
    {
        Livewire::test('pages::admin.connections')->assertSee(route('oidc.callback'));
    }

    public function test_saving_makes_no_request_at_all(): void
    {
        $this->setUpOidcProvider(on: false);
        app(PlatformSettings::class)->clearOidc();

        $this->filledIn()->call('saveOidc')->assertHasNoErrors()->assertSet('oidcConfigured', true)->assertSet('oidcOn', false);

        Http::assertNothingSent();
    }

    public function test_the_saved_provider_is_read_back_but_the_secret_never_is(): void
    {
        $page = $this->filledIn()->call('saveOidc');

        $this->assertSame(['issuer' => $this->issuer, 'client_id' => $this->clientId, 'client_secret' => 'shh-its-a-secret', 'name' => 'Home login'], app(PlatformSettings::class)->oidc());

        $page->assertSet('oidcClientSecret', '')->assertDontSee('shh-its-a-secret');
        Livewire::test('pages::admin.connections')
            ->assertSet('oidcIssuer', $this->issuer)
            ->assertSet('oidcClientId', $this->clientId)
            ->assertSet('oidcClientSecret', '')
            ->assertDontSee('shh-its-a-secret');
    }

    public function test_the_client_secret_is_protected_in_the_database(): void
    {
        $this->filledIn()->call('saveOidc');

        $stored = DB::table('platform_settings')->where('key', 'oidc')->value('value');

        $this->assertNotNull($stored);
        foreach (['shh-its-a-secret', $this->clientId, 'idp.example.com', 'Home login'] as $plain) {
            $this->assertStringNotContainsString($plain, $stored);
        }
        $this->assertStringNotContainsString('shh-its-a-secret', json_encode(DB::table('platform_settings')->get()));
    }

    public function test_a_change_is_logged_with_who_made_it_and_never_with_the_secret(): void
    {
        Log::spy();

        $this->filledIn()->call('saveOidc');

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => ($context['setting'] ?? null) === 'oidc' && ! str_contains(json_encode($context), 'shh'));
    }

    public function test_leaving_the_secret_empty_keeps_the_saved_one(): void
    {
        $this->filledIn()->call('saveOidc');

        Livewire::test('pages::admin.connections')
            ->set('oidcName', 'Renamed')
            ->call('saveOidc')
            ->assertHasNoErrors();

        $saved = app(PlatformSettings::class)->oidc();
        $this->assertSame('shh-its-a-secret', $saved['client_secret']);
        $this->assertSame('Renamed', $saved['name']);
    }

    public function test_the_secret_is_required_for_a_provider_that_has_none_yet(): void
    {
        $this->filledIn(secret: '')->call('saveOidc')->assertHasErrors(['oidcClientSecret' => 'required']);

        $this->assertNull(app(PlatformSettings::class)->oidc());
    }

    public function test_an_issuer_that_is_not_https_is_refused_with_a_sentence(): void
    {
        foreach (['http://idp.example.com', 'https://u:p@idp.example.com', 'idp.example.com', 'https://localhost'] as $issuer) {
            $this->filledIn($issuer)->call('saveOidc')->assertHasErrors('oidcIssuer');
        }

        $this->assertNull(app(PlatformSettings::class)->oidc());
    }

    public function test_every_field_is_required(): void
    {
        Livewire::test('pages::admin.connections')
            ->call('saveOidc')
            ->assertHasErrors(['oidcName', 'oidcIssuer', 'oidcClientId', 'oidcClientSecret']);
    }

    public function test_it_is_turned_on_only_after_the_provider_answered_as_a_provider_must(): void
    {
        $this->setUpOidcProvider(on: false);

        Livewire::test('pages::admin.connections')
            ->assertSet('oidcOn', false)
            ->call('turnOidcOn')
            ->assertSet('oidcOn', true)
            ->assertSet('oidcWarning', null);

        $this->assertTrue(app(PlatformSettings::class)->oidcIsOn());
        Http::assertSentCount(1); // Its discovery page, once.
    }

    public function test_a_provider_that_cannot_be_used_stays_off_and_says_why(): void
    {
        $this->setUpOidcProvider(on: false);
        $this->discovery['issuer'] = 'https://evil.example.net';

        Livewire::test('pages::admin.connections')
            ->call('turnOidcOn')
            ->assertSet('oidcOn', false)
            ->assertSee('The provider answered, but not as expected');

        $this->assertFalse(app(PlatformSettings::class)->oidcIsOn());
    }

    public function test_an_unreachable_provider_stays_off_and_says_so(): void
    {
        $this->setUpOidcProvider(on: false);
        $this->discoveryStatus = 503;

        Livewire::test('pages::admin.connections')
            ->call('turnOidcOn')
            ->assertSet('oidcOn', false)
            ->assertSeeHtml('data-test="oidc-warning"');
    }

    public function test_it_can_be_turned_off_again_and_nothing_is_asked_after(): void
    {
        $this->setUpOidcProvider();

        Livewire::test('pages::admin.connections')
            ->assertSet('oidcOn', true)
            ->call('turnOidcOff')
            ->assertSet('oidcOn', false);

        $this->app['auth']->guard()->logout();

        $this->get(route('oidc.redirect'))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_changing_where_the_provider_is_turns_it_off_until_it_is_checked_again(): void
    {
        $this->setUpOidcProvider();

        Livewire::test('pages::admin.connections')
            ->set('oidcIssuer', 'https://other.example.org')
            ->call('saveOidc')
            ->assertSet('oidcOn', false)
            ->assertSee('off until you turn it on again');

        $this->assertFalse(app(PlatformSettings::class)->oidcIsOn());
    }

    public function test_renaming_the_button_alone_keeps_it_on(): void
    {
        $this->setUpOidcProvider();

        Livewire::test('pages::admin.connections')
            ->set('oidcName', 'Family login')
            ->call('saveOidc')
            ->assertSet('oidcOn', true);
    }

    public function test_the_trust_box_is_saved_and_off_by_default(): void
    {
        $this->assertFalse(app(PlatformSettings::class)->trustProviderLogin());

        $this->filledIn()->set('oidcTrust', true)->call('saveOidc');

        $this->assertTrue(app(PlatformSettings::class)->trustProviderLogin());
    }

    public function test_removing_the_provider_clears_it_and_people_keep_their_accounts(): void
    {
        $this->setUpOidcProvider();
        $person = User::factory()->create(['email' => 'pat@example.com']);

        Livewire::test('pages::admin.connections')
            ->call('removeOidc')
            ->assertSet('oidcConfigured', false)
            ->assertSet('oidcOn', false)
            ->assertSet('oidcIssuer', '');

        $this->assertNull(app(PlatformSettings::class)->oidc());
        $this->assertNotNull($person->fresh());
    }

    public function test_what_the_page_says_cannot_be_set_from_the_browser(): void
    {
        foreach (['oidcOn' => true, 'oidcConfigured' => true] as $property => $value) {
            try {
                Livewire::test('pages::admin.connections')->set($property, $value);

                $this->fail("{$property} can be set from the browser.");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_change_is_announced_in_a_live_region_beside_the_form(): void
    {
        $this->filledIn()->call('saveOidc')->assertSeeHtml('role="status"');
    }

    public function test_a_failed_save_lists_the_problems_in_the_error_summary(): void
    {
        Livewire::test('pages::admin.connections')
            ->call('saveOidc')
            ->assertSeeHtml('data-error-summary')
            ->assertSeeHtml('href="#oidcIssuer"');
    }

    public function test_only_an_instance_admin_can_open_the_page(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create());

        $this->get(route('instance.connections'))->assertNotFound();
    }
}
