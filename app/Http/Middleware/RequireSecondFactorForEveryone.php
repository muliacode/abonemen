<?php

namespace App\Http\Middleware;

use App\Http\Controllers\OidcController;
use App\Support\PlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * When an Instance Admin requires a second factor for everyone, a signed-in User without one is sent to set one up before
 * they reach anything else (ADR 0028). A passkey counts as a second factor.
 *
 * Sign-in through the OIDC provider counts only when the Instance Admin ticked "trust the provider's sign-in", and never for an
 * Instance Admin, who must meet their own second factor (ADR 0006).
 *
 * Only what setting one up needs stays reachable: the Security page and the requests it makes, confirming the password, signing
 * out and verifying the email address. This runs on every web request, and Livewire runs it again on what a page does.
 */
class RequireSecondFactorForEveryone
{
    /** The routes that remain open to someone who has to set up a second factor. */
    private const OPEN = [
        'security.edit', 'password.confirm', 'password.confirm.store', 'password.confirmation',
        'two-factor.*', 'passkey.*', 'verification.*', 'logout', 'default-livewire.*', 'livewire.*',
    ];

    public function __construct(private PlatformSettings $settings)
    {
        //
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $this->settings->requireSecondFactorForEveryone() || $user->hasSecondFactor()) {
            return $next($request);
        }

        if (! $user->is_instance_admin && $this->settings->trustProviderLogin() && session()->get(OidcController::SIGNED_IN_BY_PROVIDER)) {
            return $next($request);
        }

        if (Str::is(self::OPEN, (string) $request->route()?->getName())) {
            return $next($request);
        }

        // The Security page says why, because it asks for the password first and a flashed message would be lost.
        return redirect()->route('security.edit');
    }
}
