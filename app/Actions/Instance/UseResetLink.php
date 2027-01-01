<?php

namespace App\Actions\Instance;

use App\Models\ResetLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Someone holding a reset link chooses a new password for its User (ADR 0025).
 *
 * It changes the password and nothing else about the account. It signs nobody in, so a User with a second factor
 * still needs it to sign in afterwards. It does not read or write any protected data: the keys that protect it
 * belong to the platform and to each Household, not to a password (ADR 0005).
 */
class UseResetLink
{
    /**
     * Returns false when the link cannot be used, whatever the reason.
     */
    public function handle(string $token, string $password): bool
    {
        return DB::transaction(function () use ($token, $password) {
            $link = ResetLink::where('token_hash', ResetLink::hashToken($token))->lockForUpdate()->first();

            if ($link === null || ! $link->isUsable()) {
                return false;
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

            return true;
        });
    }
}
