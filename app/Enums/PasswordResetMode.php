<?php

namespace App\Enums;

/**
 * How a forgotten password is handled on the platform (ADR 0025): the User asks for an email, or asks the Instance Admin.
 */
enum PasswordResetMode: string
{
    case SelfService = 'self_service';
    case AdminAssisted = 'admin_assisted';

    /**
     * Get the plain words for the choice.
     */
    public function label(): string
    {
        return match ($this) {
            self::SelfService => __('By email'),
            self::AdminAssisted => __('Ask the instance operator'),
        };
    }

    /**
     * Get what the choice means, in a sentence an Instance Admin can choose by.
     */
    public function description(): string
    {
        return match ($this) {
            self::SelfService => __('People get a reset link by email. Needs email to be set up.'),
            self::AdminAssisted => __('The page tells people to ask you. You create a reset link on the Users page and hand it over yourself.'),
        };
    }
}
