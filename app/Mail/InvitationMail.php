<?php

namespace App\Mail;

use App\Models\Household;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent to the address an Owner invites. It carries exactly what the email Disclosure says: the name of the
 * Household, the name of the person who invited them and the link to join, plus the day the link stops working.
 */
class InvitationMail extends HouseholdMail
{
    public function __construct(
        Household $household,
        public readonly ?string $inviter,
        public readonly string $url,
        public readonly CarbonInterface $expiresAt,
    ) {
        parent::__construct($household);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('You are invited to join :household on Abonemen', ['household' => $this->household->name]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.invitation', with: [
            'householdName' => $this->household->name,
            'inviter' => $this->inviter,
            'url' => $this->url,
            'expires' => $this->expiresAt->copy()->setTimezone($this->household->timezone)->translatedFormat('j F Y'),
        ]);
    }
}
