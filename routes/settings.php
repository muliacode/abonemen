<?php

use App\Http\Controllers\HouseholdExportController;
use App\Http\Middleware\EnsureHouseholdMembership;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::livewire('settings/profile', 'pages::settings.profile')->name('profile.edit');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('settings/appearance', 'pages::settings.appearance')->name('appearance.edit');

    Route::livewire('settings/language', 'pages::settings.language')->name('language.edit');

    Route::livewire('settings/security', 'pages::settings.security')
        ->middleware(
            when(
                Features::canManageTwoFactorAuthentication()
                && Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword'),
                ['password.confirm'],
                [],
            ),
        )
        ->name('security.edit');

    Route::livewire('settings/households', 'pages::households.index')->name('households.index');

    Route::middleware(EnsureHouseholdMembership::class)->group(function () {
        Route::livewire('settings/households/{household}', 'pages::households.edit')->name('households.edit');
        Route::livewire('settings/households/{household}/connections', 'pages::households.connections')->name('households.connections');
        Route::livewire('settings/households/{household}/members', 'pages::households.members')->name('households.members');
        Route::livewire('settings/households/{household}/categories', 'pages::households.categories')->name('households.categories');
        Route::livewire('settings/households/{household}/budgets', 'pages::households.budgets')->name('households.budgets');
        Route::livewire('settings/households/{household}/export', 'pages::households.export')->name('households.export');

        // Reading and decrypting a whole Household is the heaviest request there is, so it is throttled.
        Route::get('settings/households/{household}/export/{format}', HouseholdExportController::class)
            ->whereIn('format', ['json', 'csv'])
            ->middleware('throttle:exports')
            ->name('households.export.download');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
