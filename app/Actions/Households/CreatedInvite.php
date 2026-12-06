<?php

namespace App\Actions\Households;

use App\Models\Invite;

/**
 * A new Invite with the one chance to see its link: only a hash of the token is stored.
 */
final readonly class CreatedInvite
{
    public function __construct(
        public Invite $invite,
        public string $token,
        public bool $emailed = false,
    ) {
        //
    }

    /**
     * The link to give the invited person.
     */
    public function url(): string
    {
        return route('invites.show', $this->token);
    }

    public function withEmailed(bool $emailed): self
    {
        return new self($this->invite, $this->token, $emailed);
    }
}
