<?php

namespace App\Http\Middleware;

use App\Support\KeyCustody;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A new instance's first Instance Admin cannot go on before the recovery key is backed up: every page leads to
 * that step until it is done (ADR 0030). Everyone else, and every install that already has its key, is unaffected.
 *
 * What setting up a second factor needs stays reachable as well, so that an instance that asks everyone for one (ADR 0028)
 * never sends its first Instance Admin round in a circle between the two steps.
 */
class RequireRecoveryKeyBackup
{
    /** The routes that stay open while the recovery key is not backed up. */
    private const OPEN = [
        'setup.recovery-key', 'recovery-key.download', 'logout',
        'security.edit', 'password.confirm', 'password.confirm.store', 'password.confirmation', 'two-factor.*', 'passkey.*', 'verification.*',
    ];

    public function __construct(private KeyCustody $custody)
    {
        //
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->is_instance_admin !== true
            || $request->routeIs(self::OPEN)
            // The step itself is a Livewire component, and its actions are requests of their own.
            || $request->hasHeader('X-Livewire')
            || ! $this->custody->recoveryKeyIsRequired()) {
            return $next($request);
        }

        return redirect()->route('setup.recovery-key');
    }
}
