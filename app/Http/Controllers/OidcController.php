<?php

namespace App\Http\Controllers;

use App\Actions\Oidc\IdentifyUser;
use App\Exceptions\OidcException;
use App\Models\User;
use App\Support\Oidc\OidcClient;
use App\Support\PlatformSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Contracts\LoginResponse;
use Throwable;

/**
 * Signing in through the OIDC provider (ADR 0028): one way to and one way back. Both answer 404 while OIDC is off, so that an
 * instance that did not set it up shows nothing, and both only ever send a person to the sign-in screen with a plain sentence
 * when something goes wrong.
 *
 * What it does for a person is identify a User (IdentifyUser) and sign them in. What a sign-in through the provider is worth is
 * decided here and nowhere else: it never counts as an Instance Admin's second factor, and it counts as anyone else's only when
 * the Instance Admin trusts the provider's own.
 */
class OidcController extends Controller
{
    /** The session key of the sign-in that is waiting for the provider's answer. */
    private const PENDING = 'oidc.pending';

    /** The session key that says this sign-in had no second factor of ours: who is signed in got here through the provider alone. */
    public const SIGNED_IN_BY_PROVIDER = 'oidc.login';

    public function __construct(private PlatformSettings $settings)
    {
        //
    }

    /**
     * Send the browser to the provider's own sign-in page.
     */
    public function redirect(Request $request, OidcClient $client): RedirectResponse
    {
        abort_unless($this->settings->oidcIsOn(), 404);

        try {
            $authorization = $client->begin(route('oidc.callback'));
        } catch (OidcException $exception) {
            return $this->refuse($exception);
        }

        // Single use: the callback takes it out of the session, so an answer can be used once and a replay finds nothing.
        $request->session()->put(self::PENDING, $authorization->pending);

        return redirect()->away($authorization->url);
    }

    /**
     * The provider sends the browser back with a code. Check the sign-in it belongs to, and sign the person in.
     */
    public function callback(Request $request, OidcClient $client, IdentifyUser $identify, LoginResponse $response): mixed
    {
        abort_unless($this->settings->oidcIsOn(), 404);

        // Taken out at once, whatever follows: a sign-in can be answered only once.
        $pending = $this->pendingFrom($request->session()->pull(self::PENDING));

        try {
            if ($request->query->has('error')) {
                throw OidcException::denied();
            }

            $code = $request->query('code');
            $state = $request->query('state');

            if ($pending === null || time() - $pending['at'] > OidcClient::LIFETIME) {
                throw OidcException::expired();
            }

            if (! is_string($code) || $code === '' || ! is_string($state) || ! hash_equals($pending['state'], $state)) {
                throw OidcException::mismatch();
            }

            $user = $identify->handle($client->complete($pending, $code, route('oidc.callback')));
        } catch (OidcException $exception) {
            return $this->refuse($exception);
        } catch (Throwable $exception) {
            // Whatever it was, the person is told the same thing, and nothing the provider sent is written to the log.
            Log::error('Signing in through OIDC failed.', ['error' => class_basename($exception)]);

            return $this->refuse(OidcException::badAnswer());
        }

        return $this->signIn($request, $user, $response);
    }

    /**
     * Sign the person in, or hand them to their own second factor first.
     *
     * An Instance Admin with two-factor authentication always meets its challenge, as does anyone with it unless the Instance
     * Admin trusts the provider's own. A passkey cannot be asked for here, so a session that got in through the provider alone
     * carries a mark, which the Instance Admin section treats as not having passed a second factor.
     */
    private function signIn(Request $request, User $user, LoginResponse $response): mixed
    {
        $trusted = ! $user->is_instance_admin && $this->settings->trustProviderLogin();

        if ($user->hasEnabledTwoFactorAuthentication() && ! $trusted) {
            $request->session()->regenerate();
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => false]);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SIGNED_IN_BY_PROVIDER, true);

        // The provider has just checked the person, and an account made here has no password to confirm with. Confirming it
        // lets them reach Security to set up a first second factor. Someone who already has one is asked for the password as
        // always, so that switching it off or adding another takes more than the provider's word, and an Instance Admin has a
        // password and is asked for it too.
        if (! $user->is_instance_admin && ! $user->hasSecondFactor()) {
            $request->session()->put('auth.password_confirmed_at', time());
        }

        return $response->toResponse($request);
    }

    /**
     * What was remembered when the sign-in began, or null when there is nothing (or nothing whole) to go on.
     *
     * @return array{state: string, nonce: string, verifier: string, issuer: string, at: int}|null
     */
    private function pendingFrom(mixed $remembered): ?array
    {
        if (! is_array($remembered) || ! is_int($remembered['at'] ?? null)) {
            return null;
        }

        foreach (['state', 'nonce', 'verifier', 'issuer'] as $key) {
            if (! is_string($remembered[$key] ?? null)) {
                return null;
            }
        }

        return ['state' => $remembered['state'], 'nonce' => $remembered['nonce'], 'verifier' => $remembered['verifier'], 'issuer' => $remembered['issuer'], 'at' => $remembered['at']];
    }

    private function refuse(OidcException $exception): RedirectResponse
    {
        Log::notice('A sign-in through OIDC was refused.', ['reason' => $exception->reason]);

        return redirect()->route('login')->withErrors(['oidc' => $exception->userMessage()]);
    }
}
