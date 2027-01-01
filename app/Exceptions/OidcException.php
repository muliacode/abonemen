<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when signing in through the OIDC provider cannot go on. It is caught where the sign-in is handled and becomes one plain
 * sentence on the sign-in screen, never a technical detail: what the provider sent is not shown to the person and is not logged.
 */
final class OidcException extends RuntimeException
{
    public const NOT_AVAILABLE = 'not_available';

    public const UNSAFE_ADDRESS = 'unsafe_address';

    public const UNREACHABLE = 'unreachable';

    public const BAD_DISCOVERY = 'bad_discovery';

    public const DENIED = 'denied';

    public const EXPIRED = 'expired';

    public const MISMATCH = 'mismatch';

    public const BAD_ANSWER = 'bad_answer';

    public const BAD_TOKEN = 'bad_token';

    public const NO_EMAIL = 'no_email';

    public const EMAIL_NOT_VERIFIED = 'email_not_verified';

    public const ACCOUNT_NOT_VERIFIED = 'account_not_verified';

    public const LINKED_TO_ANOTHER = 'linked_to_another';

    public const REGISTRATION_CLOSED = 'registration_closed';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /**
     * OIDC is off, or has no provider: nothing is asked of anyone.
     */
    public static function notAvailable(): self
    {
        return new self('Signing in through OIDC is not on.', self::NOT_AVAILABLE);
    }

    /**
     * An address the provider gave, or the Instance Admin typed, is not one this may ask: not https, not a plain host name, or
     * on a network this must never reach.
     */
    public static function unsafeAddress(): self
    {
        return new self('An address of the provider is not one the platform may ask.', self::UNSAFE_ADDRESS);
    }

    public static function unreachable(): self
    {
        return new self('The provider could not be reached.', self::UNREACHABLE);
    }

    /**
     * The provider's discovery document is not the one for the issuer that was configured, or lacks what a sign-in needs.
     */
    public static function badDiscovery(): self
    {
        return new self('The provider\'s configuration is not usable.', self::BAD_DISCOVERY);
    }

    /**
     * The person declined at the provider, or the provider refused them.
     */
    public static function denied(): self
    {
        return new self('The provider did not sign the person in.', self::DENIED);
    }

    /**
     * There is no sign-in waiting for this answer, or it waited too long: a replayed or stale link.
     */
    public static function expired(): self
    {
        return new self('The sign-in expired or was never started here.', self::EXPIRED);
    }

    /**
     * The answer does not carry the state that was sent, or the provider changed in between.
     */
    public static function mismatch(): self
    {
        return new self('The answer does not belong to this sign-in.', self::MISMATCH);
    }

    public static function badAnswer(): self
    {
        return new self('The provider sent an answer that cannot be used.', self::BAD_ANSWER);
    }

    /**
     * The ID token failed a check: signature, issuer, audience, expiry or nonce.
     */
    public static function badToken(): self
    {
        return new self('The provider\'s ID token did not pass its checks.', self::BAD_TOKEN);
    }

    public static function noEmail(): self
    {
        return new self('The provider did not share an email address.', self::NO_EMAIL);
    }

    public static function emailNotVerified(): self
    {
        return new self('The provider has not verified the email address.', self::EMAIL_NOT_VERIFIED);
    }

    /**
     * An account with the address exists, but its own address was never verified, so the provider's word cannot be matched to it.
     */
    public static function accountNotVerified(): self
    {
        return new self('The account with this address has not verified its email address.', self::ACCOUNT_NOT_VERIFIED);
    }

    /**
     * The account is already linked to another person at the provider.
     */
    public static function linkedToAnother(): self
    {
        return new self('The account is linked to another sign-in of this provider.', self::LINKED_TO_ANOTHER);
    }

    /**
     * Nobody here has this address and nobody may register (ADR 0008): no open registration and no Invite for it.
     */
    public static function registrationClosed(): self
    {
        return new self('Registration is closed and there is no Invite for this address.', self::REGISTRATION_CLOSED);
    }

    /**
     * Say what went wrong, for the person signing in, in words that help them and give nothing away.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            self::DENIED => __('You were not signed in. Try again, or use your password.'),
            self::EXPIRED => __('That sign-in took too long or was already used. Start again.'),
            self::NO_EMAIL => __('Your provider did not share an email address, so we cannot tell which account is yours.'),
            self::EMAIL_NOT_VERIFIED => __('Your provider has not verified your email address yet. Verify it there, then try again.'),
            self::ACCOUNT_NOT_VERIFIED => __('An account with your email address exists, but it has not verified that address. Sign in with your password and verify it first.'),
            self::LINKED_TO_ANOTHER => __('This account is already linked to a different sign-in from your provider. Use your password, or ask the person who runs this server.'),
            self::REGISTRATION_CLOSED => __('Registration is closed here, and nobody has invited this email address. Ask the person who runs this server, or an Owner of a Household, to invite you.'),
            self::UNREACHABLE, self::BAD_DISCOVERY, self::UNSAFE_ADDRESS => __('The provider could not be reached right now. Use your password, or try again later.'),
            default => __('Signing in through your provider did not work. Try again, or use your password.'),
        };
    }

    /**
     * Say what went wrong to the Instance Admin who turned OIDC on, who can do something about it.
     */
    public function adminMessage(): string
    {
        return match ($this->reason) {
            self::UNSAFE_ADDRESS => __('That address is not allowed. It must start with https:// and lead to a server on the internet or on your own network, never to this machine.'),
            self::UNREACHABLE => __('The provider could not be reached. Check the address, and that this server can reach it.'),
            self::BAD_DISCOVERY => __('The provider answered, but not as expected. Its issuer must be exactly the address you entered, and it must offer the code flow with PKCE.'),
            default => __('The provider sent an answer that cannot be used.'),
        };
    }
}
