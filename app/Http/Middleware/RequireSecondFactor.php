<?php

namespace App\Http\Middleware;

use App\Http\Controllers\OidcController;
use App\Support\PlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * An Instance Admin enters their section only with a second factor set up: confirmed two-factor
 * authentication or a passkey. A password alone is not enough to run the instance, unless the
 * instance chose not to require it (General).
 *
 * Signing in through the OIDC provider is not a second factor (ADR 0028): a session that got in that way, with none of ours
 * passed, is ended and the admin is asked to sign in again with their password and second factor or their passkey.
 */
class RequireSecondFactor
{
    public function __construct(private PlatformSettings $settings)
    {
        //
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->settings->requireSecondFactor() && ! $request->user()->hasSecondFactor()) {
            // The Security page says why, because it asks for the password first and a flashed message would be lost.
            return redirect()->route('security.edit');
        }

        if ($this->settings->requireSecondFactor() && session()->get(OidcController::SIGNED_IN_BY_PROVIDER)) {
            Auth::logout();
            session()->invalidate();
            session()->regenerateToken();

            return redirect()->route('login')->with('status', __('The Instance Admin section needs your second factor. Sign in with your password and your second factor, or with your passkey.'));
        }

        return $next($request);
    }
}
