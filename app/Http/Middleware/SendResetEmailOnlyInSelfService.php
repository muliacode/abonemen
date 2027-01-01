<?php

namespace App\Http\Middleware;

use App\Support\PasswordResets;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When forgotten passwords are handled by the Instance Admin (ADR 0025), asking for a reset email does nothing: no email
 * goes out, no token is made, and the answer is the same for every address, so that it says nothing about who has an
 * account. The person lands on the page that tells them to ask the instance operator.
 */
class SendResetEmailOnlyInSelfService
{
    public function __construct(private PasswordResets $resets)
    {
        //
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->resets->isAdminAssisted()) {
            return redirect()->route('password.request');
        }

        return $next($request);
    }
}
