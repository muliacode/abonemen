<?php

namespace App\Http\Controllers;

use App\Actions\Instance\UseResetLink;
use App\Concerns\PasswordValidationRules;
use App\Models\ResetLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page behind a reset link an Instance Admin made (ADR 0025). Whoever holds the link may choose a new password for
 * its User, once. It shows no account details, signs nobody in, and answers every link that cannot be used alike, so
 * that it says nothing about why.
 */
class ResetLinkController extends Controller
{
    use PasswordValidationRules;

    public function show(string $token): Response
    {
        return $this->usable($token) ? $this->page('pages::auth.reset-link', ['token' => $token]) : $this->unusable();
    }

    public function update(Request $request, UseResetLink $useResetLink, string $token): RedirectResponse|Response
    {
        if (! $this->usable($token)) {
            return $this->unusable();
        }

        $validated = $request->validate(['password' => $this->passwordRules()]);

        if (! $useResetLink->handle($token, $validated['password'])) {
            return $this->unusable();
        }

        // Not signed in: the User still goes through their second factor, as on any sign-in.
        return redirect()->route('login')->with('status', __('Your password is changed. Log in with the new one.'));
    }

    private function usable(string $token): bool
    {
        return ResetLink::findByToken($token)?->isUsable() ?? false;
    }

    private function unusable(): Response
    {
        return $this->page('pages::auth.reset-link-unusable', [], 404);
    }

    /**
     * A page that carries a link's token in its address. It is not kept, and the address is not sent on to any other site.
     *
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, array $data, int $status = 200): Response
    {
        return response()->view($view, $data, $status)->withHeaders([
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
