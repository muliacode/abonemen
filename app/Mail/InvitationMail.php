<?php

namespace App\Mail;

use App\Models\Invite;
use App\ValueObjects\Formats;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent to the address an Owner invites. It carries exactly what the email Disclosure says: the name of the
 * Household, the name of the person who invited them and the link to join, plus the day the link stops working.
 */
class InvitationMail extends HouseholdMail
{
    public function __construct(public readonly Invite $invite, public readonly string $url)
    {
        parent::__construct($invite->household);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('You are invited to join :household on Abonemen', ['household' => $this->household->name]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.invitation', with: [
            'householdName' => $this->household->name,
            'inviter' => $this->invite->invitedBy?->label(),
            'url' => $this->url,
            'expires' => $this->invite->lastDay(Formats::automatic(app()->getLocale())),
        ]);
    }
}
