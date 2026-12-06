<?php

namespace App\Actions\Households;

use App\Enums\Connection;
use App\Mail\InvitationMail;
use App\Support\Connections;
use Illuminate\Support\Facades\Log;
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
                ->send(new InvitationMail($created->invite, $created->url()));
        } catch (Throwable $exception) {
            // The transport's own message can carry the invited address and the server's details, so only the kind of
            // failure is logged, as for every other change that touches a Household.
            Log::warning('Invitation email could not be sent.', [
                'household_id' => $household->id,
                'exception' => $exception::class,
            ]);

            return false;
        }

        return true;
    }
}
