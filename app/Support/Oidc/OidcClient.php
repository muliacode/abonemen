<?php

namespace App\Support\Oidc;

use App\Data\OidcAuthorization;
use App\Data\OidcClaims;
use App\Data\OidcDiscovery;
use App\Exceptions\OidcException;
use App\Support\PlatformSettings;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Throwable;

/**
 * Signs a person in through the one OIDC provider an Instance Admin set up: the authorization code flow with PKCE, state and a
 * nonce, against the endpoints the provider's discovery document names (ADR 0028).
 *
 * It asks only for what identifies a person ("openid email profile") and nothing is requested while OIDC is off: every way in
 * checks the switch before the first request is made. Every request goes through OidcHttp, and the ID token is checked in full
 * before anything in it is believed: its signature against the provider's published keys (firebase/php-jwt, asymmetric
 * algorithms only, so an attacker cannot pass off "none" or a key as a shared secret), then issuer, audience, expiry and nonce.
 * The library is used for the signature and the time checks alone; what the claims must say is decided here, in plain sight.
 */
class OidcClient
{
    /** What is asked of the provider. Fixed: nothing here needs more than who the person is. */
    public const SCOPES = 'openid email profile';

    /** How long a sign-in may wait at the provider, in seconds. */
    public const LIFETIME = 600;

    /** The clock difference between this server and the provider that is forgiven, in seconds. */
    private const LEEWAY = 60;

    /** Signature algorithms that are accepted, and the key type each needs. Never "none" and never a shared-secret one. */
    private const ALGORITHMS = [
        'RS256' => 'RSA', 'RS384' => 'RSA', 'RS512' => 'RSA',
        'PS256' => 'RSA', 'PS384' => 'RSA', 'PS512' => 'RSA',
        'ES256' => 'EC', 'ES384' => 'EC',
    ];

    public function __construct(private PlatformSettings $settings, private OidcHttp $http)
    {
        //
    }

    /**
     * Begin a sign-in: where to send the browser, and what to remember until it comes back.
     *
     * @throws OidcException
     */
    public function begin(string $redirectUri): OidcAuthorization
    {
        $provider = $this->provider();
        $discovery = $this->discover($provider);

        $state = bin2hex(random_bytes(24));
        $nonce = bin2hex(random_bytes(24));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $provider['client_id'],
            'redirect_uri' => $redirectUri,
            'scope' => self::SCOPES,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return new OidcAuthorization(
            $discovery->authorizationEndpoint.(str_contains($discovery->authorizationEndpoint, '?') ? '&' : '?').$query,
            ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'issuer' => $discovery->issuer, 'at' => time()],
        );
    }

    /**
     * Finish a sign-in: exchange the code, check the ID token in full and say who the person is.
     *
     * @param  array{state: string, nonce: string, verifier: string, issuer: string, at: int}  $pending
     *
     * @throws OidcException
     */
    public function complete(array $pending, string $code, string $redirectUri): OidcClaims
    {
        $provider = $this->provider();
        $discovery = $this->discover($provider);

        // The provider was changed while the person was away, or a different one answered: this is not the sign-in that began.
        if (! hash_equals($pending['issuer'], $discovery->issuer)) {
            throw OidcException::mismatch();
        }

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $pending['verifier'],
        ];

        if ($discovery->secretInBody) {
            $form += ['client_id' => $provider['client_id'], 'client_secret' => $provider['client_secret']];
        }

        $tokens = $this->http->postForm(
            $discovery->tokenEndpoint,
            $discovery->internal,
            $form,
            $discovery->secretInBody ? null : [$provider['client_id'], $provider['client_secret']],
        );

        $idToken = $tokens['id_token'] ?? null;

        if (! is_string($idToken) || $idToken === '') {
            throw OidcException::badAnswer();
        }

        $payload = $this->verify($idToken, $discovery, $provider['client_id'], $pending['nonce']);
        $subject = $payload['sub'];

        $email = $payload['email'] ?? null;
        $verified = $payload['email_verified'] ?? null;
        $name = $payload['name'] ?? $payload['preferred_username'] ?? null;

        // A provider that keeps the address out of the ID token gives it at its userinfo endpoint, for the same person.
        $accessToken = $tokens['access_token'] ?? null;

        if ($email === null && $discovery->userinfoEndpoint !== null && is_string($accessToken) && $accessToken !== '') {
            $info = $this->http->get($discovery->userinfoEndpoint, $discovery->internal, ['Authorization' => 'Bearer '.$accessToken]);

            if (($info['sub'] ?? null) !== $subject) {
                throw OidcException::badToken();
            }

            $email = $info['email'] ?? null;
            $verified = $info['email_verified'] ?? null;
            $name ??= $info['name'] ?? $info['preferred_username'] ?? null;
        }

        return new OidcClaims(
            issuer: $discovery->issuer,
            subject: $subject,
            email: is_string($email) && $email !== '' ? $email : null,
            // The claim is a boolean; a few providers send it as the word. Anything else is not verified.
            emailVerified: $verified === true || $verified === 'true',
            name: is_string($name) && trim($name) !== '' ? trim($name) : null,
        );
    }

    /**
     * Check that the provider can be used, by asking for its discovery document. Used only when the Instance Admin turns OIDC
     * on, so that a provider that cannot work is found out then and not by the first person to try it.
     *
     * @param  array{issuer: string, client_id: string, client_secret: string, name: string}  $provider
     *
     * @throws OidcException
     */
    public function check(array $provider): void
    {
        $this->discover($provider);
    }

    /**
     * The provider that was set up, when signing in through it is on.
     *
     * @return array{issuer: string, client_id: string, client_secret: string, name: string}
     *
     * @throws OidcException
     */
    private function provider(): array
    {
        $provider = $this->settings->oidcIsOn() ? $this->settings->oidc() : null;

        return $provider ?? throw OidcException::notAvailable();
    }

    /**
     * Read the provider's discovery document and check it is the one for the issuer that was set up, and that it offers what a
     * sign-in needs here: the code flow with PKCE.
     *
     * @param  array{issuer: string, client_id: string, client_secret: string, name: string}  $provider
     *
     * @throws OidcException
     */
    private function discover(array $provider): OidcDiscovery
    {
        $issuer = $provider['issuer'];

        if (OidcHttp::problemWithIssuer($issuer) !== null) {
            throw OidcException::unsafeAddress();
        }

        $internal = $this->http->isInternal($issuer);
        $document = $this->http->get(rtrim($issuer, '/').'/.well-known/openid-configuration', $internal);

        $named = $document['issuer'] ?? null;

        // The document must be the issuer's own: the same address, give or take a trailing slash. Its "iss" is what tokens carry.
        if (! is_string($named) || rtrim($named, '/') !== rtrim($issuer, '/')) {
            throw OidcException::badDiscovery();
        }

        $endpoints = [];

        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            $endpoints[$key] = $document[$key] ?? null;

            if (! is_string($endpoints[$key]) || ! OidcHttp::isBrowserAddress($endpoints[$key])) {
                throw OidcException::badDiscovery();
            }
        }

        $userinfo = $document['userinfo_endpoint'] ?? null;

        if ($userinfo !== null && (! is_string($userinfo) || ! OidcHttp::isBrowserAddress($userinfo))) {
            throw OidcException::badDiscovery();
        }

        // What is advertised must include what is used. A provider that says nothing is taken at its word when it is asked.
        $this->mustOffer($document, 'response_types_supported', 'code');
        $this->mustOffer($document, 'code_challenge_methods_supported', 'S256');

        $methods = $document['token_endpoint_auth_methods_supported'] ?? null;
        $secretInBody = is_array($methods) && ! in_array('client_secret_basic', $methods, true) && in_array('client_secret_post', $methods, true);

        return new OidcDiscovery($named, $endpoints['authorization_endpoint'], $endpoints['token_endpoint'], $endpoints['jwks_uri'], $userinfo, $secretInBody, $internal);
    }

    /**
     * @param  array<mixed>  $document
     *
     * @throws OidcException
     */
    private function mustOffer(array $document, string $key, string $value): void
    {
        $offered = $document[$key] ?? null;

        if ($offered !== null && (! is_array($offered) || ! in_array($value, $offered, true))) {
            throw OidcException::badDiscovery();
        }
    }

    /**
     * Check an ID token in full. Returns its claims only when the signature is the provider's, it has not expired, it was
     * issued by the provider to this client, and it answers this sign-in's nonce.
     *
     * @return array<string, mixed>
     *
     * @throws OidcException
     */
    private function verify(string $jwt, OidcDiscovery $discovery, string $clientId, string $nonce): array
    {
        try {
            $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]), true, 8, JSON_THROW_ON_ERROR);
            $algorithm = is_array($header) ? ($header['alg'] ?? null) : null;

            if (! is_string($algorithm) || ! isset(self::ALGORITHMS[$algorithm])) {
                throw OidcException::badToken();
            }

            $jwk = $this->keyFor($this->http->get($discovery->jwksUri, $discovery->internal), $header['kid'] ?? null, self::ALGORITHMS[$algorithm]);
            $key = JWK::parseKey($jwk, $algorithm) ?? throw OidcException::badToken();

            $previous = [JWT::$leeway, JWT::$timestamp];
            JWT::$leeway = self::LEEWAY;
            JWT::$timestamp = now()->getTimestamp();

            try {
                $payload = (array) JWT::decode($jwt, $key);
            } finally {
                [JWT::$leeway, JWT::$timestamp] = $previous;
            }
        } catch (OidcException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw OidcException::badToken();
        }

        $audience = $payload['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];

        $valid = isset($payload['exp'])
            && ($payload['iss'] ?? null) === $discovery->issuer
            && in_array($clientId, $audiences, true)
            // A token for several audiences must say it was this client that asked for it.
            && (count($audiences) === 1 || ($payload['azp'] ?? null) === $clientId)
            && is_string($payload['nonce'] ?? null) && hash_equals($nonce, $payload['nonce'])
            && is_string($payload['sub'] ?? null) && $payload['sub'] !== '' && strlen($payload['sub']) <= 255;

        if (! $valid) {
            throw OidcException::badToken();
        }

        return $payload;
    }

    /**
     * The published key that signed a token: the one with its id, or the only one of the right type when the token names none.
     *
     * @param  array<mixed>  $keySet
     * @return array<string, mixed>
     *
     * @throws OidcException
     */
    private function keyFor(array $keySet, mixed $keyId, string $type): array
    {
        $keys = array_values(array_filter(
            is_array($keySet['keys'] ?? null) ? $keySet['keys'] : [],
            fn (mixed $key) => is_array($key) && ($key['kty'] ?? null) === $type && ($key['use'] ?? 'sig') === 'sig',
        ));

        if ($keyId !== null) {
            $keys = array_values(array_filter($keys, fn (array $key) => ($key['kid'] ?? null) === $keyId));
        }

        if (count($keys) !== 1) {
            throw OidcException::badToken();
        }

        return $keys[0];
    }
}
