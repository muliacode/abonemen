<?php

namespace App\Actions\Instance;

use App\Models\ResetLink;

/**
 * A new reset link with the one chance to see it: only a hash of the token is stored.
 */
final readonly class CreatedResetLink
{
    public function __construct(public ResetLink $link, public string $token)
    {
        //
    }

    /**
     * The link to hand to the User.
     */
    public function url(): string
    {
        return route('reset-link.show', $this->token);
    }
}
