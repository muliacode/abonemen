<?php

namespace App\Http\Controllers;

use App\Support\KeyCustody;
use App\Support\PendingRecoveryKey;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

class RecoveryKeyController extends Controller
{
    /**
     * The step every new install goes through before anything else: its recovery key.
     */
    public function show(KeyCustody $custody): View|RedirectResponse
    {
        if (! $custody->recoveryKeyIsRequired() && ! session()->has('recovery_key_done')) {
            return redirect()->to(auth()->user()->homeUrl());
        }

        return view('pages::setup-recovery-key');
    }

    /**
     * The key that was just made, as a text file to keep. It exists only in the session of the person making it.
     */
    public function download(PendingRecoveryKey $pending): Response
    {
        $key = $pending->key();

        abort_if($key === null, 404);

        $text = implode("\n", [
            __('Abonemen recovery key'),
            '',
            $key->toString(),
            '',
            __('Keep this file somewhere safe, apart from your database and your .env file. Anyone who has it and a copy of the database can read everything in it. It cannot be made again: if it is lost, make a new one under Keys in the Instance Admin section.'),
            '',
        ]);

        return response($text, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="abonemen-recovery-key.txt"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
