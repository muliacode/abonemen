<?php

namespace App\Http\Controllers;

use App\Actions\Instance\CreateInstanceAdmin;
use App\Actions\Instance\EnsureMasterKey;
use App\Exceptions\ProtectionException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class SetupController extends Controller
{
    public function show(EnsureMasterKey $masterKey): View
    {
        $this->abortUnlessOpen();

        return view('pages::setup', [
            'masterKeyWillBeMade' => $masterKey->willMakeOne(),
            'masterKeyProblem' => $masterKey->problem()?->getMessage(),
        ]);
    }

    public function store(Request $request, CreateInstanceAdmin $createInstanceAdmin, EnsureMasterKey $masterKey): RedirectResponse
    {
        $expected = $this->abortUnlessOpen();

        $given = $request->input('token');

        if (! is_string($given) || ! hash_equals($expected, $given)) {
            throw ValidationException::withMessages(['token' => __('That is not the setup token.')]);
        }

        try {
            $masterKey->handle();
        } catch (ProtectionException $e) {
            throw $e->asValidation('master_key');
        }

        $admin = $createInstanceAdmin->handle($request->all());

        abort_if($admin === null, 404);

        Auth::login($admin);

        // The recovery key comes before anything else: it cannot be skipped (ADR 0030).
        return redirect()->route('setup.recovery-key');
    }

    /**
     * Setup exists only while a token is configured and nobody runs the instance yet.
     *
     * @return non-empty-string The configured token
     */
    private function abortUnlessOpen(): string
    {
        $token = config('abonemen.setup_token');

        abort_unless(is_string($token) && $token !== '' && CreateInstanceAdmin::isOpen(), 404);

        return $token;
    }
}
