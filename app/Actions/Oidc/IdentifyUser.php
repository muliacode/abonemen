<?php

namespace App\Actions\Oidc;

use App\Data\OidcClaims;
use App\Exceptions\OidcException;
use App\Models\Invite;
use App\Models\OidcIdentity;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Says which User a checked OIDC sign-in is, and only that (ADR 0028). It never makes a Household and never joins one: that still
 * takes an Invite or, on an open instance, the person's own choice afterwards.
 *
 * In order: a person who signed in through this provider before is found by the provider's own subject, whatever address the
 * provider shows now. Otherwise the address the provider vouches for is matched to an account, but only to one whose address was
 * verified here too (else the account could be one someone registered with an address that is not theirs) and only if that
 * account has no other identity at this provider. An address nobody here has makes a new account only where a person could
 * register anyway: registration is open, or an Invite waits for exactly that address (ADR 0008).
 */
class IdentifyUser
{
    public function __construct(private PlatformSettings $settings)
    {
        //
    }

    /**
     * @throws OidcException
     */
    public function handle(OidcClaims $claims): User
    {
        $provider = OidcIdentity::providerIndex($claims->issuer);
        $subject = OidcIdentity::subjectIndex($claims->issuer, $claims->subject);

        $known = OidcIdentity::where('subject_index', $subject)->first();

        if ($known !== null) {
            $known->forceFill(['last_used_at' => now()])->save();

            return $known->user;
        }

        $email = $claims->email === null ? null : mb_strtolower(trim($claims->email));

        if ($email === null || strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw OidcException::noEmail();
        }

        if (! $claims->emailVerified) {
            throw OidcException::emailNotVerified();
        }

        return DB::transaction(function () use ($claims, $email, $provider, $subject) {
            $user = User::whereEmail($email)->first();

            if ($user !== null) {
                if (! $user->hasVerifiedEmail()) {
                    throw OidcException::accountNotVerified();
                }

                if (OidcIdentity::where('user_id', $user->getKey())->where('provider_index', $provider)->exists()) {
                    throw OidcException::linkedToAnother();
                }
            } else {
                if (! $this->settings->registrationIsOpen() && ! Invite::pendingExistsFor($email)) {
                    throw OidcException::registrationClosed();
                }

                $user = $this->register($claims, $email);
            }

            OidcIdentity::create([
                'user_id' => $user->getKey(),
                'provider_index' => $provider,
                'subject_index' => $subject,
                'last_used_at' => now(),
            ]);

            return $user;
        });
    }

    /**
     * An account for a person the provider vouches for. Its password is one nobody knows: signing in is the provider's job, and
     * a password can still be chosen through "forgot your password". The address is verified, because the provider did that.
     */
    private function register(OidcClaims $claims, string $email): User
    {
        $user = User::create([
            'name' => Str::limit($claims->name ?? Str::before($email, '@'), 255, ''),
            'email' => $email,
            'password' => Str::random(64),
            'locale' => app()->getLocale(),
        ]);

        // Not fillable, so that no form can ever set it.
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }
}
