<?php

use App\Actions\Subscriptions\SubscriptionLogos;
use App\Enums\Connection;
use App\Enums\IconFetch;
use App\Models\Household;
use App\Models\Subscription;
use App\Support\Connections;
use App\Support\Logos\WebsiteIconFetcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Upload, replace or remove a Subscription's logo, or fetch the website's icon when the Household has switched that on.
 * Only whoever may change the Subscription sees it. The upload itself is a plain form post to SubscriptionLogoController,
 * so that the picture is never kept as a file in a temporary folder.
 */
new class extends Component {
    #[Locked]
    public Household $household;

    #[Locked]
    public int $subscriptionId;

    public function mount(Household $household, int $subscription): void
    {
        $this->household = $household;
        $this->subscriptionId = $household->subscriptions()->findOrFail($subscription)->id;

        Gate::authorize('view', $this->model());
    }

    public function remove(SubscriptionLogos $logos): void
    {
        $subscription = $this->model();

        Gate::authorize('update', $subscription);

        $logos->remove($subscription);

        $this->finish(__('Logo removed.'));
    }

    /**
     * Ask the website for its icon. The Household's switch is checked by the fetcher itself, when it asks, so that a switch
     * turned off a moment ago is respected; this page only decides whether to offer the button.
     */
    public function fetchIcon(WebsiteIconFetcher $fetcher): void
    {
        $subscription = $this->model();

        Gate::authorize('update', $subscription);

        $key = 'logo-fetch:'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, 6)) {
            $this->addError('icon', __('That is a lot of tries in a short time. Wait a minute and try again.'));

            return;
        }

        RateLimiter::hit($key, 60);

        $result = $fetcher->fetch($subscription);

        if ($result === IconFetch::Saved) {
            $this->finish(__('Logo saved.'));

            return;
        }

        $this->addError('icon', match ($result) {
            IconFetch::NotAllowed => __('Fetching the website icon is not switched on for this Household.'),
            IconFetch::NoAddress => __('This Subscription has no web address to ask. Add one first, or upload a picture.'),
            default => __('No icon could be fetched from that website. You can upload a picture instead.'),
        });
    }

    #[Computed]
    public function canChange(): bool
    {
        return Gate::allows('update', $this->model());
    }

    #[Computed]
    public function hasLogo(): bool
    {
        return $this->model()->logo_updated_at !== null;
    }

    /**
     * Whether the website icon can be fetched now: the switch is on for this Household and there is an address to ask.
     */
    #[Computed]
    public function canFetch(): bool
    {
        return filled($this->model()->url) && app(Connections::class)->allows(Connection::WebsiteIcon, $this->household);
    }

    /**
     * Whether to tell the person that the website icon exists but is off, because the Instance Admin has made it available
     * and the Household's Owner has not switched it on (or must confirm again).
     */
    #[Computed]
    public function iconIsOff(): bool
    {
        $connections = app(Connections::class);

        return $connections->isAvailable(Connection::WebsiteIcon) && ! $connections->allows(Connection::WebsiteIcon, $this->household);
    }

    #[Computed]
    public function canSwitchOn(): bool
    {
        return Gate::allows('update', $this->household);
    }

    public function logoUrl(): ?string
    {
        $row = $this->model();

        return $row->logo_updated_at === null
            ? null
            : route('subscriptions.logo.show', ['current_household' => $this->household->ulid, 'subscription' => $row->id, 'v' => strtotime((string) $row->logo_updated_at)], false);
    }

    /**
     * The logo changed: go back to the Subscription, which shows it in its heading, and say so.
     */
    private function finish(string $confirmation): void
    {
        session()->flash('confirmation', $confirmation);

        $this->redirectRoute('subscriptions.show', ['current_household' => $this->household->ulid, 'subscription' => $this->subscriptionId], navigate: true);
    }

    private ?Subscription $loaded = null;

    private function model(): Subscription
    {
        return $this->loaded ??= $this->household->subscriptions()->withMax('logo as logo_updated_at', 'updated_at')->findOrFail($this->subscriptionId);
    }
}; ?>

<div>
    @if ($this->canChange)
        <section class="mt-10" aria-labelledby="logo-heading" data-test="subscription-logo-panel">
            <h2 id="logo-heading" class="text-lg font-semibold text-ink">{{ __('Logo') }}</h2>
            <p class="mt-1 max-w-prose text-muted">{{ __('A small picture that makes the list easier to scan.') }}</p>

            {{-- Both the upload (a plain form post) and the fetch (a Livewire action) report a problem here. --}}
            <x-error-summary class="mt-4" :only="['logo', 'icon']" />

            <form method="POST" action="{{ route('subscriptions.logo.store', ['current_household' => $household->ulid, 'subscription' => $subscriptionId]) }}" enctype="multipart/form-data" class="mt-4 max-w-xl space-y-4" data-test="logo-upload-form">
                @csrf

                {{-- A plain file field: Flux's own is a styled stand-in that a keyboard reaches on a wrapper, not on the field. --}}
                <flux:field>
                    <flux:label>{{ $this->hasLogo ? __('Replace the logo with a picture') : __('Upload a picture') }}</flux:label>
                    <flux:description>{{ __('PNG, JPEG or WebP, up to 512 KB. It is made into a small square, so a square picture works best.') }}</flux:description>

                    <input
                        id="logo"
                        name="logo"
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        required
                        class="block min-h-11 w-full text-ink file:me-4 file:h-11 file:cursor-pointer file:rounded-lg file:border file:border-zinc-300 file:bg-surface file:px-4 file:font-medium file:text-ink hover:file:bg-paper"
                        data-flux-control
                        data-test="logo-file"
                    >

                    <flux:error name="logo" />
                </flux:field>

                <flux:button type="submit" variant="primary" icon="arrow-up-tray" data-test="logo-upload-button">{{ $this->hasLogo ? __('Replace logo') : __('Upload logo') }}</flux:button>
            </form>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                @if ($this->canFetch)
                    <flux:button id="icon" type="button" icon="globe-alt" wire:click="fetchIcon" wire:loading.attr="disabled" wire:target="fetchIcon" data-test="logo-fetch-button">{{ __('Use the website\'s icon') }}</flux:button>
                @endif

                @if ($this->hasLogo)
                    <flux:button type="button" icon="trash" wire:click="remove" data-test="logo-remove-button">{{ __('Remove logo') }}</flux:button>
                @endif
            </div>

            @if ($this->canFetch)
                <p class="mt-2 max-w-prose text-sm text-muted" data-test="logo-fetch-note">{{ __('This sends the address of the website to that website, and nothing else.') }}</p>
            @elseif ($this->iconIsOff)
                <p class="mt-2 max-w-prose text-sm text-muted" data-test="logo-fetch-off">
                    {{ __('Fetching the website\'s icon is off for this Household.') }}
                    @if ($this->canSwitchOn)
                        <flux:link :href="route('households.connections', $household)" wire:navigate>{{ __('Switch it on under Connections') }}</flux:link>
                    @else
                        {{ __('An Owner can switch it on.') }}
                    @endif
                </p>
            @endif
        </section>
    @endif
</div>
