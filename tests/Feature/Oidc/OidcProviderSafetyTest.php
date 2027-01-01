<?php

namespace Tests\Feature\Oidc;

use App\Exceptions\OidcException;
use App\Models\User;
use App\Support\Logos\PublicAddress;
use App\Support\Logos\ResolvesHosts;
use App\Support\Oidc\OidcClient;
use App\Support\Oidc\OidcHttp;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOidcProvider;
use Tests\Fixtures\Logos\FakeHostResolver;
use Tests\TestCase;

/**
 * The provider's address is typed by an Instance Admin and the addresses in its discovery document are not ours: the platform asks
 * only what it may (ADR 0028), the way the website icon fetch does (ADR 0024).
 */
class OidcProviderSafetyTest extends TestCase
{
    use FakesOidcProvider, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpOidcProvider();
        User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
    }

    private function refusedAndNeverAsked(string $host): void
    {
        $this->assertGuest();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), $host));
    }

    // Where the provider is

    /**
     * @return array<string, array{string}>
     */
    public static function issuersThatAreNotAllowed(): array
    {
        return [
            'plain http' => ['http://idp.example.com'],
            'credentials in the address' => ['https://user:secret@idp.example.com'],
            'a query' => ['https://idp.example.com?x=1'],
            'a fragment' => ['https://idp.example.com#x'],
            'not an address' => ['idp.example.com'],
            'a host without a dot' => ['https://intranet'],
            'localhost' => ['https://localhost'],
            'an IPv6 literal' => ['https://[::1]'],
            'a number for a host' => ['https://2130706433'],
            'a file' => ['file:///etc/passwd'],
        ];
    }

    #[DataProvider('issuersThatAreNotAllowed')]
    public function test_an_issuer_that_is_not_https_on_a_plain_host_is_refused_when_typed(string $issuer): void
    {
        $this->assertNotNull(OidcHttp::problemWithIssuer($issuer));
    }

    public function test_an_ordinary_issuer_is_fine_when_typed(): void
    {
        foreach (['https://idp.example.com', 'https://idp.example.com/realms/home', 'https://idp.example.com:8443/', 'https://192.168.1.20'] as $issuer) {
            $this->assertNull(OidcHttp::problemWithIssuer($issuer), $issuer);
        }
    }

    #[DataProvider('issuersThatAreNotAllowed')]
    public function test_a_stored_issuer_that_is_not_allowed_is_never_asked(string $issuer): void
    {
        app(PlatformSettings::class)->saveOidc(['issuer' => $issuer, 'client_id' => 'x', 'client_secret' => 'y', 'name' => 'Bad']);

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesNobodyMayReach(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'loopback in another form' => ['127.1.2.3'],
            'the cloud metadata address' => ['169.254.169.254'],
            'unspecified' => ['0.0.0.0'],
            'multicast' => ['224.0.0.1'],
            'IPv6 loopback' => ['::1'],
            'IPv6 link-local' => ['fe80::1'],
            'IPv4 mapped into IPv6' => ['::ffff:127.0.0.1'],
        ];
    }

    #[DataProvider('addressesNobodyMayReach')]
    public function test_a_provider_on_an_address_nobody_may_reach_is_never_asked(string $address): void
    {
        $this->app->instance(ResolvesHosts::class, new FakeHostResolver(['idp.example.com' => [$address]]));

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));

        Http::assertNothingSent();
    }

    public function test_one_private_answer_among_public_ones_is_enough_to_refuse_a_public_provider_s_other_endpoints(): void
    {
        // The issuer resolves to a public address only. Its token page then resolves to a private one: refused.
        $this->discovery['token_endpoint'] = 'https://evil.example.net/token';
        $this->app->instance(ResolvesHosts::class, new FakeHostResolver(['idp.example.com' => ['93.184.216.34'], 'evil.example.net' => ['93.184.216.35', '10.0.0.5']]));

        $this->startSignIn();
        $this->answer()->assertRedirect(route('login'));

        $this->refusedAndNeverAsked('evil.example.net');
    }

    public function test_a_public_provider_cannot_point_the_platform_at_a_private_address(): void
    {
        $this->discovery['jwks_uri'] = 'https://192.168.1.1/jwks';

        $this->startSignIn();
        $this->answer()->assertRedirect(route('login'));

        $this->refusedAndNeverAsked('192.168.1.1');
    }

    public function test_a_public_provider_cannot_point_the_platform_at_the_metadata_address(): void
    {
        $this->discovery['token_endpoint'] = 'https://169.254.169.254/latest/meta-data';

        $this->startSignIn();
        $this->answer()->assertRedirect(route('login'));

        $this->refusedAndNeverAsked('169.254.169.254');
    }

    public function test_a_provider_on_the_private_network_is_allowed_and_so_are_its_own_endpoints(): void
    {
        $issuer = 'https://idp.home.example';
        app(PlatformSettings::class)->saveOidc(['issuer' => $issuer, 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret, 'name' => 'Home']);
        $this->discovery = array_merge($this->discovery, [
            'issuer' => $issuer,
            'authorization_endpoint' => 'https://idp.home.example/authorize',
            'token_endpoint' => 'https://idp.home.example/token',
            'jwks_uri' => 'https://idp.home.example/jwks',
        ]);
        $this->issuer = $issuer;
        Http::fake([
            'idp.home.example/.well-known/openid-configuration' => fn () => Http::response($this->discovery),
            'idp.home.example/jwks' => fn () => Http::response(['keys' => [$this->jwk('rsa', 'key-1')]]),
            'idp.home.example/token' => fn () => Http::response(['access_token' => 'a', 'id_token' => $this->idToken()]),
        ]);

        $this->get(route('oidc.redirect'))->assertRedirectContains('https://idp.home.example/authorize');
        $this->pending = session('oidc.pending');
        $this->answer()->assertRedirect();

        $this->assertAuthenticated();
    }

    public function test_a_provider_on_the_private_network_still_cannot_point_at_loopback_or_metadata(): void
    {
        $issuer = 'https://idp.home.example';
        app(PlatformSettings::class)->saveOidc(['issuer' => $issuer, 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret, 'name' => 'Home']);
        $this->discovery = array_merge($this->discovery, [
            'issuer' => $issuer,
            'authorization_endpoint' => 'https://idp.home.example/authorize',
            'token_endpoint' => 'https://127.0.0.1/token',
            'jwks_uri' => 'https://idp.home.example/jwks',
        ]);
        Http::fake(['idp.home.example/.well-known/openid-configuration' => fn () => Http::response($this->discovery)]);

        $this->get(route('oidc.redirect'))->assertRedirectContains('https://idp.home.example/authorize');
        $this->pending = session('oidc.pending');
        $this->answer()->assertRedirect(route('login'));

        $this->refusedAndNeverAsked('127.0.0.1');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function metadataAddressesInsidePrivateRanges(): array
    {
        return [
            'the Alibaba Cloud metadata address' => ['100.100.100.200'],
            'the AWS metadata address over IPv6' => ['fd00:ec2::254'],
        ];
    }

    #[DataProvider('metadataAddressesInsidePrivateRanges')]
    public function test_a_cloud_metadata_address_is_not_a_private_network_even_inside_a_private_range(string $address): void
    {
        $this->assertFalse(PublicAddress::isPrivateNetwork($address));
        $this->assertFalse(PublicAddress::isPublic($address));
    }

    public function test_a_neighbouring_address_in_the_same_private_range_is_still_a_private_network(): void
    {
        $this->assertTrue(PublicAddress::isPrivateNetwork('100.100.100.201'));
        $this->assertTrue(PublicAddress::isPrivateNetwork('fd00:ec3::254'));
    }

    public function test_a_provider_with_a_public_and_a_private_address_is_judged_as_a_public_one(): void
    {
        $this->app->instance(ResolvesHosts::class, new FakeHostResolver(['idp.example.com' => ['93.184.216.34', '10.0.0.5']]));

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));

        Http::assertNothingSent();
    }

    public function test_a_provider_whose_name_does_not_resolve_is_not_asked(): void
    {
        $this->app->instance(ResolvesHosts::class, new FakeHostResolver([]));

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));

        Http::assertNothingSent();
    }

    public function test_the_connection_is_pinned_to_the_addresses_that_were_checked_and_redirects_are_not_followed(): void
    {
        // The cURL option itself cannot be read back from a faked request, so the code that sets it is checked instead.
        $source = file_get_contents(app_path('Support/Oidc/OidcHttp.php'));

        $this->assertStringContainsString('PublicAddress::pinnedTo', $source);
        $this->assertStringContainsString('withoutRedirecting', $source);
    }

    // What the provider says about itself

    public function test_a_discovery_document_for_another_issuer_is_refused(): void
    {
        $this->discovery['issuer'] = 'https://evil.example.net';

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_trailing_slash_on_the_issuer_does_not_matter_but_tokens_must_carry_the_document_s_spelling(): void
    {
        $this->discovery['issuer'] = $this->issuer.'/';
        $this->tokenClaims = ['iss' => $this->issuer.'/'];

        $this->signInThroughProvider();

        $this->assertAuthenticated();
    }

    public function test_a_token_with_the_issuer_spelled_differently_from_the_document_is_refused(): void
    {
        $this->discovery['issuer'] = $this->issuer.'/';

        $this->signInThroughProvider()->assertRedirect(route('login'));

        $this->assertGuest();
    }

    #[DataProvider('brokenDiscovery')]
    public function test_a_discovery_document_that_lacks_what_a_sign_in_needs_is_refused(array $changes): void
    {
        $this->discovery = array_merge($this->discovery, $changes);

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function brokenDiscovery(): array
    {
        return [
            'no authorization endpoint' => [['authorization_endpoint' => null]],
            'an authorization endpoint that is not https' => [['authorization_endpoint' => 'http://idp.example.com/authorize']],
            'an authorization endpoint with credentials' => [['authorization_endpoint' => 'https://a:b@idp.example.com/authorize']],
            'a javascript authorization endpoint' => [['authorization_endpoint' => 'javascript:alert(1)']],
            'no token endpoint' => [['token_endpoint' => null]],
            'a token endpoint that is not https' => [['token_endpoint' => 'http://idp.example.com/token']],
            'no key set' => [['jwks_uri' => null]],
            'a user-info endpoint that is not https' => [['userinfo_endpoint' => 'http://idp.example.com/userinfo']],
            'no code flow' => [['response_types_supported' => ['token']]],
            'no PKCE with S256' => [['code_challenge_methods_supported' => ['plain']]],
        ];
    }

    public function test_a_provider_that_says_nothing_about_pkce_is_asked_for_it_all_the_same(): void
    {
        unset($this->discovery['code_challenge_methods_supported'], $this->discovery['response_types_supported']);

        $this->startSignIn();

        $this->assertSame('S256', $this->authorizationQuery['code_challenge_method']);
    }

    public function test_an_answer_that_is_a_list_or_not_json_is_refused(): void
    {
        foreach ([[1, 2, 3], 'just text'] as $answer) {
            $this->discoveryAnswer = $answer;

            $this->get(route('oidc.redirect'))->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }

    public function test_a_redirect_is_not_followed(): void
    {
        [$this->discoveryAnswer, $this->discoveryStatus, $this->discoveryHeaders] = ['', 302, ['Location' => 'https://evil.example.net/x']];

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.example.net'));
    }

    public function test_an_answer_that_is_too_large_is_refused(): void
    {
        $this->discoveryAnswer = str_repeat('x', 300 * 1024);

        $this->get(route('oidc.redirect'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // What is sent

    public function test_only_the_provider_is_ever_asked_and_only_with_a_plain_user_agent_and_no_cookies(): void
    {
        $this->signInThroughProvider();

        Http::assertSent(fn (Request $request) => $request->header('User-Agent') === ['Abonemen'] && $request->header('Cookie') === []);
        Http::assertSentCount(4); // Discovery twice (to begin and to finish), the token page and the keys.
        Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), 'https://idp.example.com/'));
    }

    public function test_the_requests_have_strict_timeouts(): void
    {
        $source = file_get_contents(app_path('Support/Oidc/OidcHttp.php'));

        $this->assertMatchesRegularExpression('/CONNECT_SECONDS = [1-5];/', $source);
        $this->assertMatchesRegularExpression('/REQUEST_SECONDS = (?:[1-9]|10);/', $source);
    }

    public function test_the_client_refuses_to_ask_while_off(): void
    {
        app(PlatformSettings::class)->setOidcOn(false);

        $this->expectException(OidcException::class);

        try {
            app(OidcClient::class)->begin('https://abonemen.test/auth/oidc/callback');
        } finally {
            Http::assertNothingSent();
        }
    }
}
