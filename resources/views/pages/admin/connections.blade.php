<?php

use App\Actions\ExchangeRates\FetchExchangeRates;
use App\Enums\Connection;
use App\Exceptions\ConnectionException;
use App\Exceptions\ExchangeRateException;
use App\Support\Connections;
use App\Support\ExchangeRates;
use App\Support\MailConfiguration;
use App\Support\PlatformSettings;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Connections')] class extends Component {
    /**
     * Locked, so that what the page says is what is true: only the actions below change it.
     */
    #[Locked]
    public bool $emailAvailable = false;

    #[Locked]
    public int $householdsOn = 0;

    #[Locked]
    public int $householdsWaiting = 0;

    /**
     * Whether exchange rates are on, and how fresh the newest stored rate is. Locked for the same reason.
     */
    #[Locked]
    public bool $ratesOn = false;

    #[Locked]
    public ?string $ratesDate = null;

    #[Locked]
    public bool $ratesStale = false;

    #[Locked]
    public bool $iconAvailable = false;

    #[Locked]
    public int $iconHouseholdsOn = 0;

    #[Locked]
    public int $iconHouseholdsWaiting = 0;

    /**
     * The confirmation shown beside the buttons until the admin does something else.
     */
    public ?string $status = null;

    /**
     * A problem with the last fetch, shown as a warning and not as a confirmation: a failure must not read as a success.
     */
    public ?string $ratesWarning = null;

    /**
     * The confirmation of the exchange-rates form. Apart from $status, so that each form's message appears only beside the
     * form it confirms and is announced once (docs/accessibility.md).
     */
    public ?string $ratesStatus = null;

    /**
     * The confirmation beside the website icon buttons, apart from the email one.
     */
    public ?string $iconStatus = null;

    public function mount(): void
    {
        $this->refresh();
    }

    public function makeEmailAvailable(Connections $connections): void
    {
        try {
            $connections->makeAvailable(Connection::Email);
        } catch (ConnectionException) {
            // Nobody would receive it. The page already says so, and nothing changed to confirm.
            $this->refresh();

            return;
        }

        $this->refresh();
        $this->status = __('Saved.');
    }

    public function makeEmailUnavailable(Connections $connections): void
    {
        $connections->makeUnavailable(Connection::Email);

        $this->refresh();
        $this->status = __('Saved.');
    }

    /**
     * Turn exchange rates on and fetch them at once, so that the first total does not wait for tonight's run. If the service
     * cannot be reached it stays on and the scheduled run tries again: the admin is told, and nothing else breaks.
     */
    public function turnRatesOn(PlatformSettings $settings, FetchExchangeRates $fetch): void
    {
        $settings->setExchangeRates(true);
        $this->ratesWarning = null;

        try {
            $fetch->handle();
            $this->ratesStatus = __('Saved.');
        } catch (ExchangeRateException) {
            $this->ratesStatus = null;
            $this->ratesWarning = __('Exchange rates are on, but the rates could not be fetched just now. It is tried again every evening.');
        }

        $this->refresh();
    }

    public function turnRatesOff(PlatformSettings $settings): void
    {
        $settings->setExchangeRates(false);
        $this->ratesWarning = null;

        $this->refresh();
        $this->ratesStatus = __('Saved.');
    }

    public function makeIconAvailable(Connections $connections): void
    {
        $connections->makeAvailable(Connection::WebsiteIcon);

        $this->refresh();
        $this->iconStatus = __('Saved.');
    }

    public function makeIconUnavailable(Connections $connections): void
    {
        $connections->makeUnavailable(Connection::WebsiteIcon);

        $this->refresh();
        $this->iconStatus = __('Saved.');
    }

    public function updated(): void
    {
        $this->status = null;
        $this->iconStatus = null;
        $this->ratesStatus = null;
        $this->ratesWarning = null;
    }

    /**
     * Whether anyone receives email: the same test as for account emails, and what must hold before email can be
     * made available to Households.
     */
    #[Computed]
    public function mailDelivers(): bool
    {
        return app(MailConfiguration::class)->delivers();
    }

    private function refresh(): void
    {
        $connections = app(Connections::class);
        $counts = $connections->householdCounts(Connection::Email);

        $this->emailAvailable = $connections->isAvailable(Connection::Email);
        $this->householdsOn = $counts['on'];
        $this->householdsWaiting = $counts['waiting'];

        $rates = app(ExchangeRates::class);
        $latest = $rates->latestDate();

        $this->ratesOn = $rates->areOn();
        $this->ratesDate = $latest === null ? null : Formats::current()->date($latest);
        // The ECB skips weekends and a few holidays, so a week without a new rate means they have stopped arriving.
        $this->ratesStale = $this->ratesOn && ($latest === null || $latest < CarbonImmutable::now('UTC')->startOfDay()->subDays(7));

        $iconCounts = $connections->householdCounts(Connection::WebsiteIcon);

        $this->iconAvailable = $connections->isAvailable(Connection::WebsiteIcon);
        $this->iconHouseholdsOn = $iconCounts['on'];
        $this->iconHouseholdsWaiting = $iconCounts['waiting'];
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('Connections')" :description="__('Everything this instance sends out, and whether it is on')" />

    <x-admin-nav />

    <div class="flex max-w-2xl flex-col gap-8">
        <section aria-labelledby="email-connection-heading" data-test="connection-email">
            <h2 id="email-connection-heading" class="text-base font-semibold">{{ __('Email to Households') }}</h2>
            <p class="text-muted">{{ __('Invitations and Reminders. They contain Household data, so an Owner must also switch email on for their Household.') }}</p>

            <p class="mt-3 font-medium" data-test="email-state">
                {{ $emailAvailable ? __('Available to Households') : __('Off') }}
            </p>

            @unless ($this->mailDelivers)
                <p class="mt-1" data-test="email-blocked">
                    {{ __('Set up email first. Until then nobody would receive these emails.') }}
                    <flux:link :href="route('instance.email')" wire:navigate>{{ __('Set up email') }}</flux:link>
                </p>
            @endunless

            {{-- A form, so that the status message waits inside it for the change (docs/accessibility.md). --}}
            <form wire:submit="makeEmailAvailable" class="mt-3 flex flex-wrap items-center gap-4">
                @if ($emailAvailable)
                    <flux:button type="button" wire:click="makeEmailUnavailable" data-test="email-unavailable-button">{{ __('Make email unavailable') }}</flux:button>
                @else
                    <flux:button type="submit" variant="primary" :disabled="! $this->mailDelivers" data-test="email-available-button">{{ __('Make email available to Households') }}</flux:button>
                @endif

                <x-status-message :message="$status" />
            </form>

            <dl class="mt-4 grid grid-cols-[1fr_auto] gap-x-6 gap-y-1">
                <dt>{{ __('Households that switched it on') }}</dt>
                <dd class="font-medium" data-test="households-on">{{ $householdsOn }}</dd>
                <dt>{{ __('Households that must confirm again') }}</dt>
                <dd class="font-medium" data-test="households-waiting">{{ $householdsWaiting }}</dd>
            </dl>
        </section>

        <section aria-labelledby="exchange-rates-heading" data-test="connection-exchange-rates">
            <h2 id="exchange-rates-heading" class="text-base font-semibold">{{ __('Exchange rates') }}</h2>
            <p class="text-muted">{{ __('Once a day this instance asks the Frankfurter service for the euro rates published by the European Central Bank, so that Households can see one converted total. The request is the same for everyone and carries no Household data, so no Owner needs to agree. The service only sees the address of this server.') }}</p>

            <p class="mt-3 font-medium" data-test="rates-state">
                {{ $ratesOn ? __('On') : __('Off') }}
            </p>

            @if ($ratesOn)
                <p class="mt-1" data-test="rates-latest">
                    {{ $ratesDate ? __('Newest rate: :date', ['date' => $ratesDate]) : __('No rates have arrived yet.') }}
                </p>

                @if ($ratesStale)
                    <p class="mt-1" data-test="rates-stale">{{ __('The rates are not arriving. If that goes on, totals go back to each currency.') }}</p>
                @endif
            @endif

            <form wire:submit="turnRatesOn" class="mt-3 flex flex-wrap items-center gap-4">
                @if ($ratesOn)
                    <flux:button type="button" wire:click="turnRatesOff" data-test="rates-off-button">{{ __('Turn exchange rates off') }}</flux:button>
                @else
                    <flux:button type="submit" variant="primary" data-test="rates-on-button">{{ __('Turn exchange rates on') }}</flux:button>
                @endif

                <x-status-message :message="$ratesStatus" />
            </form>

            @if ($ratesWarning)
                <p role="alert" class="mt-2 text-sm font-medium text-danger" data-test="rates-warning">{{ $ratesWarning }}</p>
            @endif
        </section>

        <section aria-labelledby="website-icon-connection-heading" data-test="connection-website-icon">
            <h2 id="website-icon-connection-heading" class="text-base font-semibold">{{ __('Website icons') }}</h2>
            <p class="text-muted">{{ __('Fetching the icon of the website of a Subscription. The address of the website is sent to that website, so an Owner must also switch it on for their Household.') }}</p>

            <p class="mt-3 font-medium" data-test="website-icon-state">
                {{ $iconAvailable ? __('Available to Households') : __('Off') }}
            </p>

            {{-- A form, so that the status message waits inside it for the change (docs/accessibility.md). --}}
            <form wire:submit="makeIconAvailable" class="mt-3 flex flex-wrap items-center gap-4">
                @if ($iconAvailable)
                    <flux:button type="button" wire:click="makeIconUnavailable" data-test="website-icon-unavailable-button">{{ __('Make website icons unavailable') }}</flux:button>
                @else
                    <flux:button type="submit" variant="primary" data-test="website-icon-available-button">{{ __('Make website icons available to Households') }}</flux:button>
                @endif

                <x-status-message :message="$iconStatus" />
            </form>

            <dl class="mt-4 grid grid-cols-[1fr_auto] gap-x-6 gap-y-1">
                <dt>{{ __('Households that switched it on') }}</dt>
                <dd class="font-medium" data-test="website-icon-households-on">{{ $iconHouseholdsOn }}</dd>
                <dt>{{ __('Households that must confirm again') }}</dt>
                <dd class="font-medium" data-test="website-icon-households-waiting">{{ $iconHouseholdsWaiting }}</dd>
            </dl>
        </section>

        <section aria-labelledby="account-emails-heading" data-test="connection-account-emails">
            <h2 id="account-emails-heading" class="text-base font-semibold">{{ __('Account emails') }}</h2>
            <p class="text-muted">{{ __('Password resets and verification links. They carry no Household data, so they depend only on email being set up.') }}</p>

            <p class="mt-3 font-medium" data-test="account-emails-state">
                {{ $this->mailDelivers ? __('On because email is set up') : __('Off until email is set up') }}
            </p>
        </section>
    </div>
</section>
