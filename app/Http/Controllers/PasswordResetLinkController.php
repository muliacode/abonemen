<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SendResetEmailOnlyInSelfService;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;

/**
 * Fortify's "email me a reset link", used as it is while forgotten passwords are reset by email. It is put in Fortify's
 * place in the container (FortifyServiceProvider), so that its routes keep working and only gain this one door.
 */
class PasswordResetLinkController extends FortifyPasswordResetLinkController
{
    public function __construct()
    {
        $this->middleware(SendResetEmailOnlyInSelfService::class)->only('store');
    }
}
