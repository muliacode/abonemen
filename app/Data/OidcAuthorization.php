<?php

namespace App\Data;

/**
 * A sign-in that has begun: where to send the browser, and what this server must remember until it comes back.
 */
final readonly class OidcAuthorization
{
    /**
     * @param  array{state: string, nonce: string, verifier: string, issuer: string, at: int}  $pending
     */
    public function __construct(public string $url, public array $pending)
    {
        //
    }
}
