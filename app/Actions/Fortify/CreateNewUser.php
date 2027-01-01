<?php

namespace App\Actions\Fortify;

use App\Actions\Households\CreateStarterHousehold;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Exceptions\ProtectionException;
use App\Models\Invite;
use App\Models\User;
use App\Support\KeyRing;
use App\Support\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private PlatformSettings $settings, private CreateStarterHousehold $createStarterHousehold)
    {
        //
    }

    /**
     * Validate and create a newly registered user, with a household of their own unless they were invited to one.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        // An account made under the wrong master key could never be read afterwards.
        try {
            app(KeyRing::class)->assertMatchesInstall();
        } catch (ProtectionException $e) {
            throw $e->asValidation('email');
        }

        // An Invite that can still be used lets its own address register while registration is closed (ADR 0008).
        $token = $input['invite'] ?? null;
        $invite = is_string($token) && $token !== '' ? Invite::findPendingByToken($token) : null;

        abort_unless($invite !== null || $this->settings->registrationIsOpen(), 403);

        if ($invite !== null) {
            $input['email'] = $invite->email;
        }

        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input, $invite) {
            $user = User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
                'locale' => app()->getLocale(),
            ]);

            // An invited person joins the Household that invited them, and has none of their own until they make one.
            if ($invite === null) {
                $this->createStarterHousehold->handle($user);
            }

            return $user;
        });
    }
}
