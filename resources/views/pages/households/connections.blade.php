<?php

use App\Enums\Connection;
use App\Enums\ConnectionState;
use App\Exceptions\ConnectionException;
use App\Models\Household;
use App\Support\Connections;
use App\Support\MailConfiguration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Connections')] class extends Component
{
    public Household $household;

    /**
     * The Owner's confirmation that they have read what is sent and where it goes. It is asked for every time.
     */
    public bool $confirmed = false;

    /**
     * Where email stands for this Household. Locked, so that the page only says what is true.
     */
    #[Locked]
    public ConnectionState $state = ConnectionState::Off;

    /**
     * Whether the Owner has switched email on, whatever the instance says now. Switching off is always possible.
     */
    #[Locked]
    public bool $switchedOn = false;

    #[Locked]
    public string $destination = '';

    public ?string $status = null;

    /**
     * The same for the website icon. It has its own tick, state and message, so that the two forms do not speak for each other.
     */
    public bool $iconConfirmed = false;

    #[Locked]
    public ConnectionState $iconState = ConnectionState::Off;

    #[Locked]
    public bool $iconSwitchedOn = false;

    public ?string $iconStatus = null;

    public function mount(Household $household): void
    {
        Gate::authorize('update', $household);

        $this->household = $household;
        $this->refresh();
    }

    public function enable(Connections $connections): void
    {
        Gate::authorize('update', $this->household);

        if (! $this->state->canBeSwitchedOn()) {
            return;
        }

        $this->validate(
            ['confirmed' => ['accepted']],
            ['confirmed.accepted' => __('Tick the box to confirm that you have read this.')],
        );

        try {
            $connections->confirm(Connection::Email, $this->household, Auth::user());
        } catch (ConnectionException) {
            $this->refresh();

            return;
        }

        $this->refresh();
        $this->status = __('Saved.');
    }

    public function disable(Connections $connections): void
    {
        Gate::authorize('update', $this->household);

        $connections->disable(Connection::Email, $this->household);

        $this->refresh();
        $this->status = __('Saved.');
    }

    public function enableIcon(Connections $connections): void
    {
        Gate::authorize('update', $this->household);

        if (! $this->iconState->canBeSwitchedOn()) {
            return;
        }

        $this->validate(
            ['iconConfirmed' => ['accepted']],
            ['iconConfirmed.accepted' => __('Tick the box to confirm that you have read this.')],
        );

        try {
            $connections->confirm(Connection::WebsiteIcon, $this->household, Auth::user());
        } catch (ConnectionException) {
            $this->refresh();

            return;
        }

        $this->refresh();
        $this->iconStatus = __('Saved.');
    }

    public function disableIcon(Connections $connections): void
    {
        Gate::authorize('update', $this->household);

        $connections->disable(Connection::WebsiteIcon, $this->household);

        $this->refresh();
        $this->iconStatus = __('Saved.');
    }

    public function updated(): void
    {
        $this->status = null;
        $this->iconStatus = null;
    }

    private function refresh(): void
    {
        $connections = app(Connections::class);

        $this->state = $connections->stateFor(Connection::Email, $this->household);
        $this->switchedOn = $connections->hasSwitchedOn(Connection::Email, $this->household);
        $this->destination = app(MailConfiguration::class)->destination();
        $this->confirmed = false;

        $this->iconState = $connections->stateFor(Connection::WebsiteIcon, $this->household);
        $this->iconSwitchedOn = $connections->hasSwitchedOn(Connection::WebsiteIcon, $this->household);
        $this->iconConfirmed = false;
    }
}; ?>

<section class="w-full">
    <x-pages::households.layout :household="$household" :heading="__('Connections')" :subheading="__('What this Household sends out, and whether it is on')">
        <div class="space-y-6" data-test="connection-email">
            <h3 class="text-base font-semibold">{{ __('Email') }}</h3>

            @php
                $message = match ($state) {
                    \App\Enums\ConnectionState::Unavailable => __('Your Instance Admin has not made email available.'),
                    \App\Enums\ConnectionState::Paused => __('Email is not delivered right now, so nothing is sent.'),
                    \App\Enums\ConnectionState::On => __('Email is on for this Household.'),
                    \App\Enums\ConnectionState::ConfirmAgain => __('Email is paused until you confirm again. The mail server or what is sent has changed since you confirmed.'),
                    \App\Enums\ConnectionState::Off => null,
                };
            @endphp

            @if ($message)
                <p class="font-medium" data-test="email-state-message">{{ $message }}</p>
            @endif

            {{-- One form, so that the status message waits inside it for the save (docs/accessibility.md). --}}
            <form wire:submit="enable" class="space-y-4">
                <x-error-summary :only="['confirmed']" />

                @if ($state->canBeSwitchedOn())
                    <x-disclosure.email :destination="$destination" />

                    <flux:checkbox id="confirmed" wire:model="confirmed" :label="__('I have read what email sends and where it goes')" data-test="confirm-checkbox" />
                @endif

                <div class="flex flex-wrap items-center gap-4">
                    @if ($state->canBeSwitchedOn())
                        <flux:button variant="primary" type="submit" data-test="enable-email-button">{{ __('Switch email on') }}</flux:button>
                    @endif

                    @if ($switchedOn)
                        <flux:button type="button" wire:click="disable" data-test="disable-email-button">{{ __('Switch email off') }}</flux:button>
                    @endif

                    <x-status-message :message="$status" />
                </div>
            </form>
        </div>

        <div class="mt-10 space-y-6" data-test="connection-website-icon">
            <h3 class="text-base font-semibold">{{ __('Website icons') }}</h3>

            @php
                $iconMessage = match ($iconState) {
                    \App\Enums\ConnectionState::Unavailable => __('Your Instance Admin has not made website icons available.'),
                    \App\Enums\ConnectionState::Paused => __('Website icons cannot be fetched right now.'),
                    \App\Enums\ConnectionState::On => __('Website icons are on for this Household. Someone who may edit a Subscription can fetch the icon of its website.'),
                    \App\Enums\ConnectionState::ConfirmAgain => __('Website icons are paused until you confirm again. What is sent has changed since you confirmed.'),
                    \App\Enums\ConnectionState::Off => __('Website icons are off. Logos can still be uploaded.'),
                };
            @endphp

            <p class="font-medium" data-test="website-icon-state-message">{{ $iconMessage }}</p>

            {{-- One form, so that the status message waits inside it for the save (docs/accessibility.md). --}}
            <form wire:submit="enableIcon" class="space-y-4">
                <x-error-summary :only="['iconConfirmed']" />

                @if ($iconState->canBeSwitchedOn())
                    <x-disclosure.website-icon />

                    <flux:checkbox id="iconConfirmed" wire:model="iconConfirmed" :label="__('I have read what fetching a website icon sends and where it goes')" data-test="confirm-icon-checkbox" />
                @endif

                <div class="flex flex-wrap items-center gap-4">
                    @if ($iconState->canBeSwitchedOn())
                        <flux:button variant="primary" type="submit" data-test="enable-icon-button">{{ __('Switch website icons on') }}</flux:button>
                    @endif

                    @if ($iconSwitchedOn)
                        <flux:button type="button" wire:click="disableIcon" data-test="disable-icon-button">{{ __('Switch website icons off') }}</flux:button>
                    @endif

                    <x-status-message :message="$iconStatus" />
                </div>
            </form>
        </div>
    </x-pages::households.layout>
</section>
