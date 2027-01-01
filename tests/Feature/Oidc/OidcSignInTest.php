<?php

namespace Tests\Feature\Oidc;

use App\Models\OidcIdentity;
use App\Models\User;
use App\Support\PlatformSettings;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOidcProvider;
use Tests\TestCase;

/**
 * Signing in through the OIDC provider: the flow itself, and every way an answer can be wrong. The provider is faked HTTP with a
 * throw-away signing key (see FakesOidcProvider), so nothing leaves the machine.
 */
class OidcSignInTest extends TestCase
{
    use FakesOidcProvider, RefreshDatabase;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpOidcProvider();
        $this->person = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
    }

    public function test_a_person_signs_in_through_the_provider_and_lands_in_their_household(): void
    {
        $response = $this->signInThroughProvider();

        $this->assertAuthenticatedAs($this->person);
        $response->assertRedirect('/'.$this->person->households()->first()->ulid.'/dashboard');
        $this->assertSame(1, OidcIdentity::count());
    }

    public function test_the_sign_in_asks_the_provider_for_a_code_with_pkce_state_and_a_nonce_and_only_the_identifying_scopes(): void
    {
        $this->startSignIn();

        $this->assertSame('code', $this->authorizationQuery['response_type']);
        $this->assertSame($this->clientId, $this->authorizationQuery['client_id']);
        $this->assertSame(route('oidc.callback'), $this->authorizationQuery['redirect_uri']);
        $this->assertSame('openid email profile', $this->authorizationQuery['scope']);
        $this->assertSame('S256', $this->authorizationQuery['code_challenge_method']);
        $this->assertSame($this->pending['state'], $this->authorizationQuery['state']);
        $this->assertSame($this->pending['nonce'], $this->authorizationQuery['nonce']);
        $this->assertGreaterThanOrEqual(32, strlen($this->authorizationQuery['state']));
        $this->assertGreaterThanOrEqual(32, strlen($this->authorizationQuery['nonce']));
    }

    public function test_the_code_is_redeemed_with_the_verifier_that_matches_the_challenge_and_the_client_credentials(): void
    {
        $this->signInThroughProvider();

        $this->assertCount(1, $this->tokenRequests);
        /** @var Request $request */
        $request = $this->tokenRequests[0];

        $this->assertSame('authorization_code', $request['grant_type']);
        $this->assertSame('code-1', $request['code']);
        $this->assertSame(route('oidc.callback'), $request['redirect_uri']);

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=');
        $this->assertSame($this->authorizationQuery['code_challenge'], $challenge, 'The verifier must answer the challenge that was sent.');

        $this->assertSame('Basic '.base64_encode($this->clientId.':'.$this->clientSecret), $request->header('Authorization')[0]);
        $this->assertArrayNotHasKey('client_secret', $request->data(), 'The secret goes in the header, not in the body.');
    }

    public function test_a_provider_that_wants_the_secret_in_the_body_gets_it_there(): void
    {
        $this->discovery['token_endpoint_auth_methods_supported'] = ['client_secret_post'];

        $this->signInThroughProvider();

        $request = $this->tokenRequests[0];
        $this->assertSame($this->clientSecret, $request['client_secret']);
        $this->assertSame($this->clientId, $request['client_id']);
        $this->assertSame([], $request->header('Authorization'));
    }

    public function test_an_es256_signed_token_is_accepted_too(): void
    {
        [$this->signWith, $this->signAlgorithm, $this->keyId] = ['ec', 'ES256', 'key-ec'];

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($this->person);
    }

    public function test_the_provider_s_name_is_on_the_sign_in_screen_only_while_it_is_on(): void
    {
        $text = fn (string $html) => preg_replace('/\s+/', ' ', strip_tags($html));

        $on = $this->get(route('login'))->assertOk()->assertSee(route('oidc.redirect'), false);
        $this->assertStringContainsString('Sign in with Home login', $text($on->getContent()));

        app(PlatformSettings::class)->setOidcOn(false);

        $off = $this->get(route('login'))->assertOk()->assertDontSee(route('oidc.redirect'), false);
        $this->assertStringNotContainsString('Home login', $text($off->getContent()));
        $off->assertDontSee('data-test="oidc-button"', false);
    }

    public function test_password_sign_in_is_unchanged(): void
    {
        $this->post(route('login.store'), ['email' => 'pat@example.com', 'password' => 'password'])
            ->assertRedirect('/'.$this->person->households()->first()->ulid.'/dashboard');

        $this->assertAuthenticatedAs($this->person);
        Http::assertNothingSent();
    }

    // Off means off

    public function test_while_it_is_off_both_ways_are_404_and_nothing_is_asked_of_the_provider(): void
    {
        app(PlatformSettings::class)->setOidcOn(false);

        $this->get(route('oidc.redirect'))->assertNotFound();
        $this->get(route('oidc.callback', ['code' => 'x', 'state' => 'y']))->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_a_provider_that_is_on_but_was_removed_is_404_as_well(): void
    {
        app(PlatformSettings::class)->clearOidc();

        $this->get(route('oidc.redirect'))->assertNotFound();
        Http::assertNothingSent();
    }

    // Tampering

    public function test_an_answer_with_another_state_is_refused(): void
    {
        $this->startSignIn();

        $this->answer(['state' => 'forged-state'])->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
        $this->assertCount(0, $this->tokenRequests, 'Nothing is redeemed for a forged answer.');
    }

    public function test_an_answer_without_a_started_sign_in_is_refused(): void
    {
        $this->get(route('oidc.callback', ['code' => 'code-1', 'state' => 'anything']))->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
        $this->assertCount(0, $this->tokenRequests);
    }

    public function test_an_answer_can_be_used_once(): void
    {
        $this->startSignIn();
        $this->answer()->assertRedirect();
        $this->assertAuthenticatedAs($this->person);

        $this->post(route('logout'));

        // The same link again, in the same browser session, finds no sign-in waiting.
        $this->session(['oidc.pending' => null]);
        $this->answer()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
        $this->assertGuest();
        $this->assertCount(1, $this->tokenRequests);
    }

    public function test_a_sign_in_that_waited_too_long_is_refused(): void
    {
        $this->startSignIn();

        $this->travel(11)->minutes();

        $this->answer()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
        $this->assertGuest();
    }

    public function test_the_provider_refusing_the_person_is_told_plainly(): void
    {
        $this->startSignIn();

        $this->get(route('oidc.callback', ['error' => 'access_denied', 'state' => $this->pending['state']]))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['oidc' => 'You were not signed in. Try again, or use your password.']);

        $this->assertGuest();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function tamperedClaims(): array
    {
        return [
            'another nonce (a replayed or substituted token)' => [['nonce' => 'not-the-one-we-sent']],
            'no nonce' => [['nonce' => self::REMOVE]],
            'another issuer' => [['iss' => 'https://evil.example.net']],
            'no issuer' => [['iss' => self::REMOVE]],
            'another audience' => [['aud' => 'someone-elses-client']],
            'several audiences without the authorised party' => [['aud' => ['abonemen-client', 'other-client']]],
            'several audiences with the wrong authorised party' => [['aud' => ['abonemen-client', 'other-client'], 'azp' => 'other-client']],
            'expired' => [['exp' => 1]],
            'no expiry' => [['exp' => self::REMOVE]],
            'not valid yet' => [['nbf' => 4102444800]],
            'no subject' => [['sub' => self::REMOVE]],
            'an empty subject' => [['sub' => '']],
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    #[DataProvider('tamperedClaims')]
    public function test_an_id_token_that_fails_a_check_signs_nobody_in(array $claims): void
    {
        $this->tokenClaims = $claims;

        $this->signInThroughProvider()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
        $this->assertSame(0, OidcIdentity::count());
    }

    public function test_several_audiences_with_the_right_authorised_party_pass(): void
    {
        $this->tokenClaims = ['aud' => ['abonemen-client', 'other-client'], 'azp' => 'abonemen-client'];

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($this->person);
    }

    public function test_a_token_signed_with_another_key_is_refused_even_under_the_right_key_id(): void
    {
        $this->signWith = 'rsa-other';

        $this->signInThroughProvider()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_a_token_that_names_an_unknown_key_is_refused(): void
    {
        $this->keyId = 'no-such-key';

        $this->signInThroughProvider()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_an_unsigned_token_is_refused(): void
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
        $this->startSignIn();

        $this->rawToken = $encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$encode([
            'iss' => $this->issuer, 'sub' => 'subject-1', 'aud' => $this->clientId, 'exp' => time() + 300,
            'nonce' => $this->pending['nonce'], 'email' => 'pat@example.com', 'email_verified' => true,
        ]).'.';

        $this->answer()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_a_token_signed_with_a_shared_secret_is_refused(): void
    {
        // The classic confusion attack: the public key, or anything else, used as an HMAC secret.
        $this->startSignIn();
        $this->rawToken = JWT::encode([
            'iss' => $this->issuer, 'sub' => 'subject-1', 'aud' => $this->clientId, 'exp' => time() + 300,
            'nonce' => $this->pending['nonce'], 'email' => 'pat@example.com', 'email_verified' => true,
        ], str_repeat('k', 64), 'HS256', 'key-1');

        $this->answer()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_a_token_that_is_not_a_token_is_refused(): void
    {
        $this->rawToken = 'not.a.jwt';

        $this->signInThroughProvider()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_a_token_answer_without_an_id_token_is_refused(): void
    {
        $this->tokenAnswer = ['access_token' => 'access-1'];

        $this->signInThroughProvider()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_a_provider_that_turns_the_code_down_is_told_plainly_and_shows_nothing_of_its_answer(): void
    {
        [$this->tokenAnswer, $this->tokenStatus] = [['error' => 'invalid_grant', 'error_description' => 'secret detail'], 400];

        $response = $this->signInThroughProvider();

        $response->assertRedirect(route('login'));
        $this->assertStringNotContainsString('secret detail', session('errors')['default']['messages']['oidc'][0]);
        $this->assertGuest();
    }

    public function test_a_provider_that_cannot_be_reached_is_told_plainly(): void
    {
        $this->startSignIn();
        Http::fake(['idp.example.com/*' => fn () => throw new ConnectionException('timed out')]);

        $this->answer()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_the_address_is_read_from_the_user_info_page_when_the_token_has_none(): void
    {
        $this->tokenClaims = ['email' => self::REMOVE, 'email_verified' => self::REMOVE];
        $this->userinfo = ['sub' => 'subject-1', 'email' => 'pat@example.com', 'email_verified' => true];

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($this->person);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://idp.example.com/userinfo' && $request->header('Authorization') === ['Bearer access-1']);
    }

    public function test_a_user_info_answer_about_someone_else_is_refused(): void
    {
        $this->tokenClaims = ['email' => self::REMOVE, 'email_verified' => self::REMOVE];
        $this->userinfo = ['sub' => 'another-subject', 'email' => 'pat@example.com', 'email_verified' => true];

        $this->signInThroughProvider()->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

        $this->assertGuest();
    }

    public function test_the_provider_s_errors_and_tokens_are_never_logged(): void
    {
        Log::spy();
        [$this->tokenAnswer, $this->tokenStatus] = [['error' => 'invalid_grant', 'error_description' => 'secret detail'], 400];

        $this->signInThroughProvider();

        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('notice')->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'secret'));
    }

    public function test_a_refusal_is_announced_in_the_error_summary_and_links_to_the_button(): void
    {
        $this->startSignIn();
        $this->answer(['state' => 'forged-state'])->assertRedirect(route('login'));

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('data-error-summary', false)
            ->assertSee('href="#oidc"', false)
            ->assertSee('id="oidc"', false)
            ->assertSee('Signing in through your provider did not work.');
    }

    public function test_a_guest_only_route_sends_a_signed_in_person_home(): void
    {
        $this->actingAs($this->person)->get(route('oidc.redirect'))->assertRedirect();

        Http::assertNothingSent();
    }
}
