<?php

namespace Tests\Concerns;

use App\Support\Logos\ResolvesHosts;
use App\Support\PlatformSettings;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\Logos\FakeHostResolver;

/**
 * A fake OIDC provider for tests: its discovery page, keys, token page and user-info page are faked HTTP, its ID tokens are signed
 * with a throw-away key (tests/Fixtures/Oidc) and its host name resolves to a public address, so that no test touches the network.
 *
 * A test changes what the provider says through the public properties before it answers: $tokenClaims overrides (or removes,
 * with REMOVE) claims of the ID token, $discovery the discovery document.
 */
trait FakesOidcProvider
{
    /** Put in $tokenClaims to leave a claim out of the ID token. */
    protected const REMOVE = '__remove__';

    protected string $issuer = 'https://idp.example.com';

    protected string $clientId = 'abonemen-client';

    protected string $clientSecret = 'client-secret-value';

    /** @var array<string, mixed> */
    protected array $tokenClaims = [];

    /** @var array<string, mixed> */
    protected array $discovery = [];

    /** What the discovery page answers instead of $discovery, with its status and headers, when a test wants it broken. */
    protected mixed $discoveryAnswer = null;

    protected int $discoveryStatus = 200;

    /** @var array<string, string> */
    protected array $discoveryHeaders = [];

    /** @var array<string, mixed> */
    protected array $userinfo = [];

    /** The signing key of the ID token: 'rsa', 'rsa-other' (an attacker's) or 'ec'. */
    protected string $signWith = 'rsa';

    protected string $signAlgorithm = 'RS256';

    protected ?string $keyId = 'key-1';

    /** A whole ID token to send as it is, instead of building one. */
    protected ?string $rawToken = null;

    /** What the token page answers, when a test wants it to say something else, and with which status. */
    protected ?array $tokenAnswer = null;

    protected int $tokenStatus = 200;

    /** @var list<Request> */
    protected array $tokenRequests = [];

    /** @var array<string, string> */
    protected array $authorizationQuery = [];

    /** @var array<string, mixed> */
    protected array $pending = [];

    /** Set the provider up as an Instance Admin would have: saved, turned on, and reachable. */
    protected function setUpOidcProvider(bool $on = true, string $name = 'Home login'): void
    {
        $this->app->instance(ResolvesHosts::class, new FakeHostResolver(['idp.example.com' => ['93.184.216.34'], 'idp.home.example' => ['192.168.1.20'], 'evil.example.net' => ['93.184.216.35']]));

        $settings = app(PlatformSettings::class);
        $settings->saveOidc(['issuer' => $this->issuer, 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret, 'name' => $name]);
        $settings->setOidcOn($on);

        $this->discovery = [
            'issuer' => $this->issuer,
            'authorization_endpoint' => 'https://idp.example.com/authorize',
            'token_endpoint' => 'https://idp.example.com/token',
            'jwks_uri' => 'https://idp.example.com/jwks',
            'userinfo_endpoint' => 'https://idp.example.com/userinfo',
            'response_types_supported' => ['code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
        ];

        Http::fake([
            'idp.example.com/.well-known/openid-configuration' => fn () => Http::response($this->discoveryAnswer ?? $this->discovery, $this->discoveryStatus, $this->discoveryHeaders),
            'idp.example.com/jwks' => fn () => Http::response(['keys' => [$this->jwk('rsa', 'key-1'), $this->jwk('rsa-other', 'key-other'), $this->jwk('ec', 'key-ec')]]),
            'idp.example.com/token' => function (Request $request) {
                $this->tokenRequests[] = $request;

                return Http::response(
                    $this->tokenAnswer ?? ['access_token' => 'access-1', 'token_type' => 'Bearer', 'id_token' => $this->rawToken ?? $this->idToken()],
                    $this->tokenStatus,
                );
            },
            'idp.example.com/userinfo' => fn () => Http::response($this->userinfo),
        ]);
    }

    /**
     * Begin a sign-in as the browser does, and keep what the server remembered and what it asked the provider.
     */
    protected function startSignIn(): TestResponse
    {
        $response = $this->get(route('oidc.redirect'));

        $response->assertRedirectContains('https://idp.example.com/authorize');

        $this->pending = session('oidc.pending');
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $this->authorizationQuery);

        return $response;
    }

    /**
     * The provider sends the browser back with a code.
     *
     * @param  array<string, string>  $query
     */
    protected function answer(array $query = []): TestResponse
    {
        return $this->get(route('oidc.callback', $query + ['code' => 'code-1', 'state' => $this->pending['state'] ?? 'none']));
    }

    protected function signInThroughProvider(): TestResponse
    {
        $this->startSignIn();

        return $this->answer();
    }

    /**
     * An ID token for the sign-in that was started, as the provider would sign it, with $tokenClaims applied.
     */
    protected function idToken(): string
    {
        $claims = array_merge([
            'iss' => $this->issuer,
            'sub' => 'subject-1',
            'aud' => $this->clientId,
            'exp' => time() + 300,
            'iat' => time(),
            'nonce' => $this->pending['nonce'] ?? null,
            'email' => 'pat@example.com',
            'email_verified' => true,
            'name' => 'Pat Person',
        ], $this->tokenClaims);

        $claims = array_filter($claims, fn (mixed $value) => $value !== self::REMOVE);

        return JWT::encode($claims, file_get_contents(base_path("tests/Fixtures/Oidc/{$this->signWith}.pem")), $this->signAlgorithm, $this->keyId);
    }

    /**
     * The public half of a test key, as the provider publishes it.
     *
     * @return array<string, string>
     */
    protected function jwk(string $key, string $id): array
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents(base_path("tests/Fixtures/Oidc/{$key}.pem"))));
        $encode = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        if ($key === 'ec') {
            return ['kty' => 'EC', 'kid' => $id, 'use' => 'sig', 'crv' => 'P-256', 'x' => $encode($details['ec']['x']), 'y' => $encode($details['ec']['y'])];
        }

        return ['kty' => 'RSA', 'kid' => $id, 'use' => 'sig', 'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e'])];
    }
}
