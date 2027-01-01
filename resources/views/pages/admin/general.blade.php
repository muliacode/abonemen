<?php

use App\Concerns\PasswordValidationRules;
use App\Enums\Locale;
use App\Enums\PasswordResetMode;
use App\Rules\HouseholdSettingRules;
use App\Support\PasswordResets;
use App\Support\PlatformSettings;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('General')] class extends Component {
    use PasswordValidationRules;

    public bool $registrationOpen = false;

    public bool $requireSecondFactor = true;

    public bool $requireSecondFactorForEveryone = false;
    public string $passwordResetMode = '';

    public string $language = '';

    public string $currency = '';

    public string $timezone = '';

    /**
     * Asked only to turn the second factor requirement off: lowering a protection needs the admin's password.
     */
    public string $password = '';

    /**
     * Whether the requirement was on when the page opened, so the password is asked only for turning it off.
     * Locked: if the browser could set it, the password for lowering a protection could be skipped.
     */
    #[Locked]
    public bool $wasRequired = true;

    /**
     * The mode the page opened with, so that a choice nobody made is not saved: an instance that has no email yet still
     * switches to email by itself once email is set up. Locked, like the other guards on this page.
     */
    #[Locked]
    public string $openedWithResetMode = '';

    /**
     * The confirmation shown next to Save until the admin changes something again.
     */
    public ?string $status = null;

    public function mount(PlatformSettings $settings, PasswordResets $resets): void
    {
        $this->passwordResetMode = $this->openedWithResetMode = $resets->mode()->value;
        $this->registrationOpen = $settings->registrationIsOpen();
        $this->requireSecondFactor = $this->wasRequired = $settings->requireSecondFactor();
        $this->requireSecondFactorForEveryone = $settings->requireSecondFactorForEveryone();
        $this->language = $settings->defaultLanguage()->value;
        $this->currency = $settings->defaultCurrency();
        $this->timezone = $settings->defaultTimezone();
    }

    public function save(PlatformSettings $settings, PasswordResets $resets): void
    {
        $loweringProtection = $this->wasRequired && ! $this->requireSecondFactor;

        $this->validate([
            'registrationOpen' => ['boolean'],
            'requireSecondFactor' => ['boolean'],
            'requireSecondFactorForEveryone' => ['boolean'],
            // Email is only offered while someone would receive the emails.
            'passwordResetMode' => ['required', Rule::enum(PasswordResetMode::class)->when(! $resets->emailIsAvailable(), fn ($rule) => $rule->only(PasswordResetMode::AdminAssisted))],
            'language' => ['required', Rule::in(Locale::codes())],
            'currency' => HouseholdSettingRules::mainCurrency(),
            'timezone' => HouseholdSettingRules::timezone(),
            'password' => $loweringProtection ? $this->currentPasswordRules() : ['nullable'],
        ]);

        $settings->openRegistration($this->registrationOpen);
        $settings->setRequireSecondFactor($this->requireSecondFactor);
        $settings->setRequireSecondFactorForEveryone($this->requireSecondFactorForEveryone);

        if ($this->passwordResetMode !== $this->openedWithResetMode) {
            $settings->setPasswordResetMode(PasswordResetMode::from($this->passwordResetMode));
            $this->openedWithResetMode = $this->passwordResetMode;
        }

        $settings->setDefaults(Locale::from($this->language), $this->currency, $this->timezone);

        $this->wasRequired = $this->requireSecondFactor;
        $this->reset('password');
        $this->status = __('Saved.');
    }

    public function updated(string $property): void
    {
        $this->status = null;
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('General')" :description="__('Choices that shape the whole instance')" />

    <x-admin-nav />

    @unless (app(\App\Support\KeyCustody::class)->hasRecoveryKey())
        {{-- Quiet on purpose: an existing install is not blocked, but it is told once more where to look. --}}
        <p class="mb-8 flex max-w-xl items-center gap-2 text-warning" data-test="recovery-key-warning">
            <flux:icon name="exclamation-triangle" variant="mini" class="shrink-0" />
            <span>{{ __('Recovery key: not set up.') }} <flux:link :href="route('instance.keys')" wire:navigate>{{ __('Set it up') }}</flux:link></span>
        </p>
    @endunless

    <form wire:submit="save" class="flex max-w-xl flex-col gap-10">
        <x-error-summary />

        <fieldset class="flex flex-col gap-5">
            <legend class="mb-1 text-lg font-semibold">{{ __('Access') }}</legend>

            <flux:switch
                id="registrationOpen"
                wire:model="registrationOpen"
                :label="__('Anyone can register')"
                :description="__('When this is off, the sign-up page explains that registration is closed and you create Users yourself.')"
                data-test="registration-switch"
            />

            {{-- Live, on purpose: turning this off must show the password field at once. See docs/accessibility.md. --}}
            <flux:switch
                id="requireSecondFactor"
                wire:model.live="requireSecondFactor"
                :label="__('Require a second factor for this section')"
                :description="__('Recommended. Instance Admins open this section only with two-factor authentication or a passkey. Turning it off is your own security decision.')"
                data-test="second-factor-switch"
            />

            @if ($wasRequired && ! $requireSecondFactor)
                <flux:input
                    id="password"
                    wire:model="password"
                    :label="__('Your password')"
                    :description="__('Confirm your password to lower this protection.')"
                    type="password"
                    required
                    autocomplete="current-password"
                    viewable
                />
            @endif

            <flux:switch
                id="requireSecondFactorForEveryone"
                wire:model="requireSecondFactorForEveryone"
                :label="__('Require a second factor for everyone')"
                :description="__('Anyone without two-factor authentication or a passkey is sent to set one up the next time they sign in, before they reach anything else.')"
                data-test="second-factor-everyone-switch"
            />
        </fieldset>

        <fieldset class="flex flex-col gap-5">
            <legend class="mb-1 text-lg font-semibold">{{ __('Forgotten passwords') }}</legend>

            @php($emailIsAvailable = app(PasswordResets::class)->emailIsAvailable())

            <flux:radio.group
                id="passwordResetMode"
                wire:model="passwordResetMode"
                :label="__('How do people get back in?')"
                :description="$emailIsAvailable ? __('You can always create a reset link for someone on the Users page, whatever you choose here.') : __('Email is not set up yet, so people cannot be emailed. You can always create a reset link for someone on the Users page.')"
                data-test="password-reset-mode"
            >
                @foreach (PasswordResetMode::cases() as $mode)
                    <flux:radio :value="$mode->value" :label="$mode->label()" :description="$mode->description()" :disabled="$mode === PasswordResetMode::SelfService && ! $emailIsAvailable" />
                @endforeach
            </flux:radio.group>

            @unless ($emailIsAvailable)
                <p><flux:link :href="route('instance.email')" wire:navigate>{{ __('Set up email') }}</flux:link></p>
            @endunless
        </fieldset>

        <fieldset class="flex flex-col gap-5">
            <legend class="mb-1 text-lg font-semibold">{{ __('New Households') }}</legend>
            <p class="-mt-2 text-muted">{{ __('What a new Household starts with. Households that exist are not changed.') }}</p>

            <flux:select id="language" wire:model="language" :label="__('Language')" :description="__('Used when neither the person nor their browser picks one.')" required>
                @foreach (Locale::cases() as $locale)
                    <flux:select.option :value="$locale->value">{{ $locale->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select id="currency" wire:model="currency" :label="__('Main currency')" required>
                @foreach (\Symfony\Component\Intl\Currencies::getNames(app()->getLocale()) as $code => $currencyName)
                    <flux:select.option :value="$code">{{ $code }} – {{ $currencyName }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select id="timezone" wire:model="timezone" :label="__('Time zone')" required>
                @foreach (timezone_identifiers_list() as $identifier)
                    <flux:select.option :value="$identifier">{{ $identifier }}</flux:select.option>
                @endforeach
            </flux:select>
        </fieldset>

        <div class="flex items-center gap-4">
            <flux:button variant="primary" type="submit" data-test="save-general-button">{{ __('Save') }}</flux:button>

            <x-status-message :message="$status" />
        </div>
    </form>
</section>
