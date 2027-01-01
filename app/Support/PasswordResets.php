<?php

namespace App\Support;

use App\Enums\PasswordResetMode;

/**
 * Decides how a forgotten password is handled right now (ADR 0025).
 *
 * The Instance Admin's choice counts, except that self-service by email is only ever in force while email reaches
 * people: with nobody receiving the emails, the page would promise a link that never comes. Before anyone has chosen,
 * email is used when it works and the Instance Admin is asked when it does not.
 */
class PasswordResets
{
    public function __construct(private PlatformSettings $settings, private MailConfiguration $mail)
    {
        //
    }

    /**
     * Whether a reset link can be sent by email: outgoing email is set up and someone receives it.
     */
    public function emailIsAvailable(): bool
    {
        return $this->mail->delivers();
    }

    /**
     * The mode in force.
     */
    public function mode(): PasswordResetMode
    {
        $chosen = $this->settings->savedPasswordResetMode() ?? PasswordResetMode::SelfService;

        return $chosen === PasswordResetMode::SelfService && $this->emailIsAvailable()
            ? PasswordResetMode::SelfService
            : PasswordResetMode::AdminAssisted;
    }

    public function isAdminAssisted(): bool
    {
        return $this->mode() === PasswordResetMode::AdminAssisted;
    }
}
