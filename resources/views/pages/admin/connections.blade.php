<?php

use App\Actions\ExchangeRates\FetchExchangeRates;
use App\Enums\Connection;
use App\Exceptions\ConnectionException;
use App\Exceptions\ExchangeRateException;
use App\Exceptions\OidcException;
use App\Support\Connections;
use App\Support\ExchangeRates;
use App\Support\MailConfiguration;
use App\Support\Oidc\OidcClient;
use App\Support\Oidc\OidcHttp;
use App\Support\PlatformSettings;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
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
     * The OIDC provider: whether sign-in through it is on and whether one is set up (locked, like the rest of what the page
     * says), and the form that sets it up. The client secret is write-only: it is never put back into the form.
     */
    #[Locked]
    public bool $oidcOn = false;

    #[Locked]
    public bool $oidcConfigured = false;

    public string $oidcName = '';

    public string $oidcIssuer = '';

    public string $oidcClientId = '';

    public string $oidcClientSecret = '';

    public bool $oidcTrust = false;

    /**
     * The confirmation of the OIDC form and the one beside its on/off button, apart so that each is announced beside the form it
     * confirms, and a warning for a provider that could not be used.
     */
    public ?string $oidcStatus = null;

    public ?string $oidcSwitchStatus = null;

    public ?string $oidcWarning = null;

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
        $this->loadOidcForm();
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

    /**
     * Save the provider. Changing where it is or how this platform signs in to it turns sign-in through it off, so that the
     * next one who turns it on is the one who tested it: turning it on asks the provider once to check.
     */
    public function saveOidc(PlatformSettings $settings): void
    {
        $current = $settings->oidc();

        $this->oidcIssuer = trim($this->oidcIssuer);

        $this->validate([
            'oidcName' => ['required', 'string', 'max:40'],
            'oidcIssuer' => ['required', 'string', 'max:2048', fn (string $attribute, mixed $value, \Closure $fail) => ($problem = OidcHttp::problemWithIssuer((string) $value)) === null ?: $fail($problem)],
            'oidcClientId' => ['required', 'string', 'max:255'],
            'oidcClientSecret' => [$current === null ? 'required' : 'nullable', 'string', 'max:1024'],
            'oidcTrust' => ['boolean'],
        ], [], [
            'oidcName' => __('Name on the button'),
            'oidcIssuer' => __('Issuer address'),
            'oidcClientId' => __('Client ID'),
            'oidcClientSecret' => __('Client secret'),
        ]);

        $provider = [
            'issuer' => $this->oidcIssuer,
            'client_id' => trim($this->oidcClientId),
            'client_secret' => $this->oidcClientSecret !== '' ? $this->oidcClientSecret : (string) $current['client_secret'],
            'name' => trim($this->oidcName),
        ];

        $keys = ['issuer', 'client_id', 'client_secret'];
        $wasOn = $settings->oidcIsOn();
        $moved = $current === null || Arr::only($current, $keys) !== Arr::only($provider, $keys);

        $settings->saveOidc($provider);
        $settings->setTrustProviderLogin($this->oidcTrust);

        if ($moved) {
            $settings->setOidcOn(false);
        }

        $this->reset('oidcClientSecret');
        $this->oidcWarning = null;
        $this->refresh();
        $this->oidcStatus = $moved && $wasOn
            ? __('Saved. Signing in through your provider is off until you turn it on again.')
            : __('Saved.');
    }

    /**
     * Turn sign-in through the provider on. The provider is asked once, for its discovery page, so that one that cannot work
     * is found out now and not by the first person who tries it. This is the only request made while it is off.
     */
    public function turnOidcOn(PlatformSettings $settings, OidcClient $client): void
    {
        $provider = $settings->oidc();
        $this->oidcWarning = null;

        if ($provider === null) {
            return;
        }

        try {
            $client->check($provider);
        } catch (OidcException $exception) {
            $this->refresh();
            $this->oidcWarning = $exception->adminMessage();

            return;
        }

        $settings->setOidcOn(true);

        $this->refresh();
        $this->oidcSwitchStatus = __('Saved.');
    }

    public function turnOidcOff(PlatformSettings $settings): void
    {
        $settings->setOidcOn(false);
        $this->oidcWarning = null;

        $this->refresh();
        $this->oidcSwitchStatus = __('Saved.');
    }

    /**
     * Take the provider away. People who signed in through it keep their accounts and their passwords.
     */
    public function removeOidc(PlatformSettings $settings): void
    {
        $settings->clearOidc();
        $settings->setTrustProviderLogin(false);
        $this->oidcWarning = null;

        $this->refresh();
        $this->loadOidcForm();
        $this->oidcStatus = __('The provider was removed.');
    }

    public function updated(): void
    {
        $this->oidcStatus = null;
        $this->oidcSwitchStatus = null;
        $this->oidcWarning = null;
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

    /**
     * Fill the form with the provider that is saved, or leave it empty. A secret never comes back.
     */
    private function loadOidcForm(): void
    {
        $settings = app(PlatformSettings::class);
        $provider = $settings->oidc();

        $this->oidcTrust = $settings->trustProviderLogin();
        $this->oidcName = $provider['name'] ?? '';
        $this->oidcIssuer = $provider['issuer'] ?? '';
        $this->oidcClientId = $provider['client_id'] ?? '';
        $this->oidcClientSecret = '';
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

        $settings = app(PlatformSettings::class);

        $this->oidcOn = $settings->oidcIsOn();
        $this->oidcConfigured = $settings->oidc() !== null;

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

        <section aria-labelledby="oidc-heading" data-test="connection-oidc">
            <h2 id="oidc-heading" class="text-base font-semibold">{{ __('Sign in through your provider') }}</h2>
            <p class="text-muted">{{ __('OpenID Connect. Lets people sign in with an identity provider you run or trust, such as Authentik, Keycloak or the one your organisation runs. This server asks only the provider: its public configuration and keys, and, when someone signs in, the sign-in itself. Nothing about a Household is sent. It only tells us who a person is: joining a Household still needs an Invite, or open registration.') }}</p>

            <p class="mt-3 font-medium" data-test="oidc-state">
                {{ $oidcOn ? __('On') : __('Off') }}
            </p>

            <form wire:submit="saveOidc" class="mt-3 flex flex-col gap-5" data-test="oidc-form">
                <x-error-summary :only="['oidcName', 'oidcIssuer', 'oidcClientId', 'oidcClientSecret']" />

                <p class="text-sm">
                    {{ __('Register this address at your provider as the redirect address:') }}
                    <code class="font-mono" data-test="oidc-callback">{{ route('oidc.callback') }}</code>
                </p>

                <flux:input id="oidcName" wire:model="oidcName" :label="__('Name on the button')" :description="__('The button reads Sign in with, followed by this name.')" required />

                <flux:input id="oidcIssuer" wire:model="oidcIssuer" :label="__('Issuer address')" :description="__('Starts with https://. Your provider shows it as its issuer.')" type="url" required />

                <flux:input id="oidcClientId" wire:model="oidcClientId" :label="__('Client ID')" required autocomplete="off" />

                <flux:input
                    id="oidcClientSecret"
                    wire:model="oidcClientSecret"
                    :label="__('Client secret')"
                    :description="$oidcConfigured ? __('Saved and kept private. Leave empty to keep it.') : __('Kept private once saved.')"
                    type="password"
                    :required="! $oidcConfigured"
                    autocomplete="off"
                />

                <flux:checkbox
                    id="oidcTrust"
                    wire:model="oidcTrust"
                    :label="__('Trust the second factor of the provider')"
                    :description="__('Only matters when a second factor is required for everyone: people who sign in through the provider then count as having one. An Instance Admin never does.')"
                    data-test="oidc-trust"
                />

                <div class="flex flex-wrap items-center gap-4">
                    <flux:button type="submit" variant="primary" data-test="oidc-save-button">{{ __('Save') }}</flux:button>

                    @if ($oidcConfigured)
                        <flux:button type="button" wire:click="removeOidc" wire:confirm="{{ __('Remove the provider? People keep their accounts and can still sign in with their password.') }}" data-test="oidc-remove-button">{{ __('Remove provider') }}</flux:button>
                    @endif

                    <x-status-message :message="$oidcStatus" />
                </div>
            </form>

            @if ($oidcConfigured)
                <form wire:submit="turnOidcOn" class="mt-6 flex flex-wrap items-center gap-4">
                    @if ($oidcOn)
                        <flux:button type="button" wire:click="turnOidcOff" data-test="oidc-off-button">{{ __('Turn sign-in through the provider off') }}</flux:button>
                    @else
                        <flux:button type="submit" variant="primary" data-test="oidc-on-button">{{ __('Check the provider and turn it on') }}</flux:button>
                    @endif

                    <x-status-message :message="$oidcSwitchStatus" />
                </form>
            @endif

            @if ($oidcWarning)
                <p role="alert" class="mt-2 text-sm font-medium text-danger" data-test="oidc-warning">{{ $oidcWarning }}</p>
            @endif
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
