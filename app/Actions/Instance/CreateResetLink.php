<?php

namespace App\Actions\Instance;

use App\Enums\ResetLinkStatus;
use App\Exceptions\ResetLinkException;
use App\Models\ResetLink;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * An Instance Admin makes a single-use link for a User who cannot sign in, to hand over outside the app (ADR 0025).
 *
 * The admin sees the link once. It lets whoever holds it choose a new password: it opens no account, and nothing here
 * reads or sets a password.
 */
class CreateResetLink
{
    /** How many links one admin can make in an hour. */
    public const PER_HOUR = 20;

    /**
     * @throws AuthorizationException when the one asking is not an Instance Admin
     * @throws ResetLinkException when the admin has made too many links lately
     */
    public function handle(User $admin, User $for): CreatedResetLink
    {
        // The section's doors already keep everyone else out. This is the last one, in case a caller skips them.
        throw_unless($admin->is_instance_admin, AuthorizationException::class);

        $key = 'reset-link-create:'.$admin->getKey();

        // Counted first and in one step, so that two requests at once cannot both slip under the cap.
        throw_if(RateLimiter::hit($key, 3600) > self::PER_HOUR, ResetLinkException::tooMany());

        $token = ResetLink::newToken();

        $link = DB::transaction(function () use ($admin, $for, $token) {
            // Only the newest link works: handing out a second one cancels the first.
            ResetLink::endPendingFor($for, ResetLinkStatus::Replaced);

            return ResetLink::create([
                'user_id' => $for->getKey(),
                'created_by_user_id' => $admin->getKey(),
                'token_hash' => ResetLink::hashToken($token),
                'expires_at' => now()->addMinutes(ResetLink::LIFETIME_MINUTES),
            ]);
        });

        Log::info('Password reset link created.', ['reset_link_id' => $link->id, 'by_user_id' => $admin->getKey(), 'user_id' => $for->getKey()]);

        return new CreatedResetLink($link, $token);
    }
}
