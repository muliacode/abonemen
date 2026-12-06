<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when an Invite cannot be made, or cannot be used.
 */
final class InviteException extends RuntimeException
{
    public const ALREADY_MEMBER = 'already_member';

    public const ALREADY_INVITED = 'already_invited';

    public const MEMBER_TAKEN = 'member_taken';

    public const MEMBER_LINKED = 'member_linked';

    public const MEMBER_UNKNOWN = 'member_unknown';

    public const UNUSABLE = 'unusable';

    public const EMAIL_MISMATCH = 'email_mismatch';

    public const UNVERIFIED = 'unverified';

    public const ALREADY_JOINED = 'already_joined';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /**
     * The address already belongs to a User who is a Member of the Household.
     */
    public static function alreadyMember(): self
    {
        return new self('That address already belongs to a Member of this Household.', self::ALREADY_MEMBER);
    }

    /**
     * An Invite for the address is already waiting.
     */
    public static function alreadyInvited(): self
    {
        return new self('A pending Invite for that address already exists.', self::ALREADY_INVITED);
    }

    /**
     * Another pending Invite already points at the Member.
     */
    public static function memberTaken(): self
    {
        return new self('Another pending Invite already points at that Member.', self::MEMBER_TAKEN);
    }

    /**
     * The Member is already linked to a User.
     */
    public static function memberLinked(): self
    {
        return new self('That Member is already linked to a User.', self::MEMBER_LINKED);
    }

    /**
     * The Member is not part of the Household.
     */
    public static function memberUnknown(): self
    {
        return new self('That Member is not part of this Household.', self::MEMBER_UNKNOWN);
    }

    /**
     * The link cannot be used: it is expired, already used, revoked, unknown, or its Member is gone or taken.
     *
     * Deliberately one reason for all of them, so that the person holding a link learns nothing more than that.
     */
    public static function unusable(): self
    {
        return new self('This Invite cannot be used.', self::UNUSABLE);
    }

    /**
     * The person is signed in with another address than the one that was invited.
     */
    public static function emailMismatch(): self
    {
        return new self('This Invite is for another email address.', self::EMAIL_MISMATCH);
    }

    /**
     * The invited address has not been verified yet.
     */
    public static function unverified(): self
    {
        return new self('The email address has to be verified before joining.', self::UNVERIFIED);
    }

    /**
     * The person accepting already belongs to the Household.
     */
    public static function alreadyJoined(): self
    {
        return new self('This User already belongs to the Household.', self::ALREADY_JOINED);
    }

    /**
     * The field of the Invite form this refusal is about.
     */
    public function field(): string
    {
        return match ($this->reason) {
            self::ALREADY_MEMBER, self::ALREADY_INVITED => 'email',
            self::MEMBER_TAKEN, self::MEMBER_LINKED, self::MEMBER_UNKNOWN => 'memberId',
            default => 'invites',
        };
    }

    /**
     * Say what went wrong, for the person who asked for it.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            self::UNUSABLE => __('This invite can\'t be used. It may have expired, been used or been withdrawn. Ask the Owner for a new one.'),
            self::EMAIL_MISMATCH => __('This invite is for another email address. Sign in with the address it was sent to.'),
            self::UNVERIFIED => __('Verify your email address first, then come back to this link to join.'),
            self::ALREADY_JOINED => __('You already belong to this Household.'),
            self::ALREADY_MEMBER => __('That person is already a Member of this Household.'),
            self::ALREADY_INVITED => __('That address already has a pending Invite. Revoke it, or get a new link from it.'),
            self::MEMBER_TAKEN => __('Another Invite is already waiting for that Member.'),
            self::MEMBER_LINKED => __('That Member can already sign in.'),
            self::MEMBER_UNKNOWN => __('That Member is not part of this Household.'),
            default => __('That could not be saved.'),
        };
    }
}
