<?php

namespace App\Actions\Households;

use App\Enums\Connection;
use App\Mail\InvitationMail;
use App\Support\Connections;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendInvitation
{
    /**
     * Email the link while the Household's email Connection is on, in the language the Owner is using now.
     *
     * It is sent straight away, not queued: a queued message would keep the link readable in the jobs table. A mail
     * server that fails does not lose the Invite, which the Owner can still copy.
     *
     * @return bool whether an email was sent
     */
    public function handle(CreatedInvite $created): bool
    {
        $household = $created->invite->household;

        if (! app(Connections::class)->allows(Connection::Email, $household)) {
            return false;
        }

        try {
            Mail::to($created->invite->email)
                ->locale(app()->getLocale())
                ->send(new InvitationMail($household, $created->invite->invitedBy?->label(), $created->url(), $created->invite->expires_at));
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return true;
    }
}
