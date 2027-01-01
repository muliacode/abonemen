<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent to a User after someone used a reset link an Instance Admin made for them (ADR 0025), so that a password nobody
 * asked for does not go unnoticed.
 *
 * It is plain on purpose: it says the password was changed and whom to tell, and has no link, no name and no detail of
 * who made the change. It carries no Household data, so it depends on email being set up and on nothing else (ADR 0007).
 */
class PasswordChangedMail extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your Abonemen password was changed'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.password-changed');
    }
}
