<?php

use App\Http\Controllers\InviteController;
use App\Http\Controllers\OidcController;
use App\Http\Controllers\RecoveryKeyController;
use App\Http\Controllers\ResetLinkController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\SubscriptionLogoController;
use App\Http\Middleware\EnsureHouseholdMembership;
use App\Http\Middleware\EnsureInstanceAdmin;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::get('setup', [SetupController::class, 'show'])->name('setup');
Route::post('setup', [SetupController::class, 'store'])->name('setup.store');

// The recovery key a new install must back up before its Instance Admin can go on (ADR 0029). It sits outside the
// Instance Admin section because the section asks for a second factor, which this person has not set up yet.
Route::middleware(['auth', EnsureInstanceAdmin::class])->group(function () {
    Route::get('setup/recovery-key', [RecoveryKeyController::class, 'show'])->name('setup.recovery-key');
    Route::get('recovery-key/download', [RecoveryKeyController::class, 'download'])->name('recovery-key.download');
});

// The link in an Invite. Anyone holding it can open it, so it is throttled and answers every unusable link alike.
Route::prefix('invites/{token}')->middleware('throttle:invites')->group(function () {
    Route::get('/', [InviteController::class, 'show'])->name('invites.show');
    Route::get('register', [InviteController::class, 'register'])->middleware('guest')->name('invites.register');
    Route::post('/', [InviteController::class, 'join'])->middleware('auth')->name('invites.join');
});

// Signing in through the Instance Admin's OIDC provider (ADR 0028). Both ways answer 404 while it is off.
Route::prefix('auth/oidc')->middleware(['guest', 'throttle:oidc'])->group(function () {
    Route::get('redirect', [OidcController::class, 'redirect'])->name('oidc.redirect');
    Route::get('callback', [OidcController::class, 'callback'])->name('oidc.callback');
});

// The link an Instance Admin hands over to a User who cannot sign in (ADR 0025). Anyone holding it can open it, so it is
// throttled and answers every unusable link alike.
Route::prefix('reset-link/{token}')->middleware('throttle:reset-link')->group(function () {
    Route::get('/', [ResetLinkController::class, 'show'])->name('reset-link.show');
    Route::post('/', [ResetLinkController::class, 'update'])->name('reset-link.update');
});

Route::prefix('{current_household}')
    ->middleware(['auth', 'verified', EnsureHouseholdMembership::class])
    ->group(function () {
        Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

        Route::livewire('subscriptions', 'pages::subscriptions.index')->name('subscriptions.index');
        Route::livewire('subscriptions/new', 'pages::subscriptions.create')->name('subscriptions.create');
        Route::livewire('subscriptions/{subscription}', 'pages::subscriptions.show')->whereNumber('subscription')->name('subscriptions.show');
        Route::livewire('subscriptions/{subscription}/edit', 'pages::subscriptions.edit')->whereNumber('subscription')->name('subscriptions.edit');

        // The logo is protected data: it is read and written only through these, never as a file.
        Route::get('subscriptions/{subscription}/logo', [SubscriptionLogoController::class, 'show'])->whereNumber('subscription')->name('subscriptions.logo.show');
        Route::post('subscriptions/{subscription}/logo', [SubscriptionLogoController::class, 'store'])->whereNumber('subscription')->middleware('throttle:logos')->name('subscriptions.logo.store');

        Route::livewire('payments', 'pages::payments.index')->name('payments.index');
    });

require __DIR__.'/settings.php';
require __DIR__.'/instance.php';
