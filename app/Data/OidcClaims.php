<?php

namespace App\Data;

/**
 * What a checked sign-in says about a person: who they are at the provider and, if shared, the email address and whether
 * the provider vouches for it. Nothing here is trusted until the ID token has passed every check.
 */
final readonly class OidcClaims
{
    public function __construct(
        public string $issuer,
        public string $subject,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name,
    ) {
        //
    }
}
