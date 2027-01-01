<?php

namespace App\Data;

/**
 * What a sign-in needs to know about the provider, from its discovery document.
 *
 * $internal is true when the provider sits on a private network, which is then the only kind of address its other endpoints may
 * have (ADR 0028).
 */
final readonly class OidcDiscovery
{
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $jwksUri,
        public ?string $userinfoEndpoint,
        public bool $secretInBody,
        public bool $internal,
    ) {
        //
    }
}
