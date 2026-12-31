<?php

namespace App\Data;

/**
 * A pending Invite as the Members page lists it.
 */
readonly class InviteRow
{
    public function __construct(
        public int $id,
        public string $email,
        public string $roleLabel,
        public string $roleDescription,
        public ?string $memberLabel,
        public string $lastDay,
    ) {
        //
    }
}
