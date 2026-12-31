<?php

use App\Http\Controllers\InviteController;
use App\Http\Controllers\SetupController;
use App\Http\Middleware\EnsureHouseholdMembership;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::get('setup', [SetupController::class, 'show'])->name('setup');
Route::post('setup', [SetupController::class, 'store'])->name('setup.store');

// The link in an Invite. Anyone holding it can open it, so it is throttled and answers every unusable link alike.
Route::prefix('invites/{token}')->middleware('throttle:invites')->group(function () {
    Route::get('/', [InviteController::class, 'show'])->name('invites.show');
    Route::get('register', [InviteController::class, 'register'])->middleware('guest')->name('invites.register');
    Route::post('/', [InviteController::class, 'join'])->middleware('auth')->name('invites.join');
});

Route::prefix('{current_household}')
    ->middleware(['auth', 'verified', EnsureHouseholdMembership::class])
    ->group(function () {
        Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

        Route::livewire('subscriptions', 'pages::subscriptions.index')->name('subscriptions.index');
        Route::livewire('subscriptions/new', 'pages::subscriptions.create')->name('subscriptions.create');
        Route::livewire('subscriptions/{subscription}', 'pages::subscriptions.show')->whereNumber('subscription')->name('subscriptions.show');
        Route::livewire('subscriptions/{subscription}/edit', 'pages::subscriptions.edit')->whereNumber('subscription')->name('subscriptions.edit');

        Route::livewire('payments', 'pages::payments.index')->name('payments.index');
    });

require __DIR__.'/settings.php';
require __DIR__.'/instance.php';
