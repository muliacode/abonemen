<?php

namespace App\Actions\Instance;

use App\Mail\PasswordChangedMail;
use App\Models\ResetLink;
use App\Models\User;
use App\Support\PasswordResets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Someone holding a reset link chooses a new password for its User (ADR 0025).
 *
 * It changes the password and nothing else about the account. It signs nobody in, so a User with a second factor
 * still needs it to sign in afterwards. It does not read or write any protected data: the keys that protect it
 * belong to the platform and to each Household, not to a password (ADR 0005).
 *
 * Whoever holds the link may not be the User, so while email reaches people the User is told that their password was
 * changed. Without email, the record of the link is the only trace.
 */
class UseResetLink
{
    public function __construct(private PasswordResets $resets)
    {
        //
    }

    /**
     * Returns false when the link cannot be used, whatever the reason.
     */
    public function handle(string $token, string $password): bool
    {
        $user = DB::transaction(function () use ($token, $password) {
            $link = ResetLink::where('token_hash', ResetLink::hashToken($token))->lockForUpdate()->first();

            if ($link === null || ! $link->isUsable()) {
                return null;
            }

            $user = $link->user;

            // Used first, so that the User changing (below) does not also mark it as stopped.
            $link->forceFill(['used_at' => now()])->save();

            // A new remember token ends every "remember me" cookie, and the sessions ended below make the other devices
            // sign in again with the new password.
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
            }

            // A reset link emailed before is no use any more either.
            Password::broker(config('fortify.passwords'))->deleteToken($user);

            Log::info('Password reset link used.', ['reset_link_id' => $link->id, 'user_id' => $user->getKey()]);

            return $user;
        });

        if ($user === null) {
            return false;
        }

        $this->tell($user);

        return true;
    }

    /**
     * Tell the User their password was changed. A notice that cannot be sent never undoes the change, and the transport's
     * own message is not logged: it can carry an address or the server's details.
     */
    private function tell(User $user): void
    {
        if (! $this->resets->emailIsAvailable()) {
            return;
        }

        try {
            Mail::to($user)->send(new PasswordChangedMail);
        } catch (Throwable $exception) {
            Log::warning('Password changed notice could not be sent.', ['user_id' => $user->getKey(), 'exception' => $exception::class]);
        }
    }
}
