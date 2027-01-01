<?php

namespace App\Auth;

use App\Exceptions\ProtectionException;
use App\Support\BlindIndex;
use App\Support\KeyRing;
use Illuminate\Auth\EloquentUserProvider;

/**
 * Finds users by email through the blind index, because the stored email is encrypted, after checking that the master key
 * is the one the install was made with.
 */
class ProtectedUserProvider extends EloquentUserProvider
{
    /**
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(array $credentials)
    {
        // With the wrong master key no email matches, which would look like a wrong password. Say what is wrong instead.
        try {
            app(KeyRing::class)->assertMatchesInstall();
        } catch (ProtectionException $e) {
            throw $e->asValidation('email');
        }

        if (isset($credentials['email']) && is_string($credentials['email'])) {
            $credentials['email_index'] = BlindIndex::of($credentials['email']);

            unset($credentials['email']);
        }

        return parent::retrieveByCredentials($credentials);
    }
}
