<?php

namespace App\Data;

/**
 * Someone who may be sent Reminders in a Household, as the plain facts the decision needs: who they are, whether they
 * are an Owner (every Subscription) and which Member they are (the Subscriptions that Member holds).
 */
readonly class ReminderRecipient
{
    public function __construct(
        public int $userId,
        public bool $isOwner,
        public int $memberId,
    ) {
        //
    }

    /**
     * Whether Reminders about a Subscription held by the Member are for this person.
     */
    public function isFor(int $holderId): bool
    {
        return $this->isOwner || $this->memberId === $holderId;
    }
}
