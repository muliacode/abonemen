<?php

namespace App\Http\Controllers;

use App\Actions\Households\AcceptInvite;
use App\Exceptions\InviteException;
use App\Exceptions\MemberException;
use App\Models\Invite;
use App\Rules\MemberRules;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page behind an Invite link. Whoever holds the link may read who invited them, sign in or create an account for
 * the invited address, and, once signed in as that address, join with one explicit click.
 *
 * Every link that cannot be used is answered the same way, so that it reveals nothing about why.
 */
class InviteController extends Controller
{
    public function show(Request $request, string $token): View|Response
    {
        $invite = $this->usable($token);

        if ($invite === null) {
            return $this->unusable();
        }

        $user = $request->user();

        // Signing in, registering and verifying all end by coming back here.
        if ($user === null || ! $user->hasVerifiedEmail()) {
            $request->session()->put('url.intended', route('invites.show', $token));
        }

        return view('pages::invites.show', [
            'invite' => $invite,
            'token' => $token,
            'state' => $this->stateFor($invite, $request),
            'inviter' => $invite->invitedBy?->label(),
            'memberLabel' => $invite->member?->label(),
        ]);
    }

    public function register(Request $request, string $token): View|Response
    {
        $invite = $this->usable($token);

        if ($invite === null) {
            return $this->unusable();
        }

        $request->session()->put('url.intended', route('invites.show', $token));

        return view('pages::invites.register', ['invite' => $invite, 'token' => $token]);
    }

    public function join(Request $request, AcceptInvite $acceptInvite, string $token): RedirectResponse|Response
    {
        $validated = $request->validate(['nickname' => MemberRules::nickname()]);
        $back = redirect()->route('invites.show', $token);

        try {
            $member = $acceptInvite->handle($token, $request->user(), $validated['nickname'] ?? null);
        } catch (InviteException $exception) {
            return $exception->reason === InviteException::UNUSABLE
                ? $this->unusable()
                : $back->withErrors(['invite' => $exception->userMessage()]);
        } catch (MemberException $exception) {
            return $exception->reason === MemberException::LABEL_TAKEN
                ? $back->withErrors(['nickname' => $exception->userMessage(filled($validated['nickname'] ?? null))])
                : $back->withErrors(['invite' => $exception->userMessage()]);
        }

        return redirect()
            ->route('dashboard', ['current_household' => $member->household->ulid])
            ->with('confirmation', __('You joined :household.', ['household' => $member->household->name]));
    }

    /**
     * The Invite behind a link, if it can still be used.
     */
    private function usable(string $token): ?Invite
    {
        $invite = Invite::findByToken($token);

        return $invite?->isPending() ? $invite : null;
    }

    private function unusable(): Response
    {
        return response()->view('pages::invites.unusable', [], 404);
    }

    /**
     * Where the person holding the link stands: not signed in, signed in as the wrong address, not yet verified,
     * already a Member, or ready to join.
     */
    private function stateFor(Invite $invite, Request $request): string
    {
        $user = $request->user();

        return match (true) {
            $user === null => 'guest',
            mb_strtolower(trim($user->email)) !== $invite->email => 'mismatch',
            ! $user->hasVerifiedEmail() => 'unverified',
            $user->belongsToHousehold($invite->household) => 'member',
            default => 'ready',
        };
    }
}
