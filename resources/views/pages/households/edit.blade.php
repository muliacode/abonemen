<?php

use App\Actions\Payments\ChangeTrackingMode;
use App\Enums\TrackingMode;
use App\Models\Household;
use App\Rules\HouseholdSettingRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Symfony\Component\Intl\Currencies;

new class extends Component
{
    public Household $household;

    public string $name = '';

    public string $mainCurrency = '';

    public string $timezone = '';

    public int|string $reminderLeadDays = '';

    public string $trackingMode = '';

    /**
     * The confirmation shown next to the form until the User changes something again.
     */
    public ?string $status = null;

    public function mount(Household $household): void
    {
        Gate::authorize('view', $household);

        $this->household = $household;
        $this->name = $household->name;
        $this->mainCurrency = $household->main_currency;
        $this->timezone = $household->timezone;
        $this->reminderLeadDays = $household->reminderLeadDays();
        $this->trackingMode = $household->tracking_mode->value;
    }

    public function updateHousehold(ChangeTrackingMode $changeTrackingMode): void
    {
        Gate::authorize('update', $this->household);

        $validated = $this->validate([
            'name' => HouseholdSettingRules::name(),
            'mainCurrency' => HouseholdSettingRules::mainCurrency(),
            'timezone' => HouseholdSettingRules::timezone(),
            'reminderLeadDays' => HouseholdSettingRules::reminderLeadDays(),
            'trackingMode' => HouseholdSettingRules::trackingMode(),
        ]);

        // One save: the settings and the mode are never half applied.
        DB::transaction(function () use ($validated, $changeTrackingMode) {
            $this->household->update([
                'name' => $validated['name'],
                'main_currency' => $validated['mainCurrency'],
                'timezone' => $validated['timezone'],
                // Only a number the Owner actually changed is stored, so saving the name alone keeps following the platform default.
                ...((int) $validated['reminderLeadDays'] === $this->household->reminderLeadDays() ? [] : ['reminder_lead_days' => (int) $validated['reminderLeadDays']]),
            ]);

            // Choosing Recorded starts it today; choosing Projected again keeps every stored Payment (ADR 0004, 0019).
            $changeTrackingMode->handle($this->household, TrackingMode::from($validated['trackingMode']));
        });

        $this->status = __('Household updated.');
    }

    public function updated(): void
    {
        $this->status = null;
    }

    #[Computed]
    public function canUpdate(): bool
    {
        return Gate::allows('update', $this->household);
    }

    public function render()
    {
        $title = $this->canUpdate
            ? __('Edit :name', ['name' => $this->household->name])
            : __('View :name', ['name' => $this->household->name]);

        return $this->view()->title($title);
    }
}; ?>

<section class="w-full">
    <x-pages::households.layout :household="$household" :heading="__('Details')" :subheading="__('Manage your household settings')">
        <div class="space-y-6">
            @if ($this->canUpdate)
                <form wire:submit="updateHousehold" class="space-y-6">
                    <x-error-summary />

                    <flux:input id="name" wire:model="name" :label="__('Household name')" required data-test="household-name-input" />

                    <flux:select id="mainCurrency" wire:model="mainCurrency" :label="__('Main currency')" :description="__('When exchange rates are on, totals in other currencies are converted into this one. It never changes a price you entered.')" required data-test="household-currency-input">
                        @foreach (Currencies::getNames(app()->getLocale()) as $code => $currencyName)
                            <flux:select.option :value="$code">{{ $code }} – {{ $currencyName }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select id="timezone" wire:model="timezone" :label="__('Time zone')" required data-test="household-timezone-input">
                        @foreach (timezone_identifiers_list() as $identifier)
                            <flux:select.option :value="$identifier">{{ $identifier }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input id="reminderLeadDays" wire:model="reminderLeadDays" type="number" min="1" :max="HouseholdSettingRules::MAX_REMINDER_LEAD_DAYS" step="1" inputmode="numeric" :label="__('Remind me X days before')" :description="__('How many days ahead Reminders are emailed and listed as needing your attention.')" required data-test="household-reminder-lead-days-input" />

                    <flux:radio.group id="trackingMode" wire:model="trackingMode" :label="__('How do you track payments?')" data-test="household-tracking-mode">
                        @foreach (TrackingMode::cases() as $mode)
                            <flux:radio :value="$mode->value" :label="$mode->label()" :description="$mode->description()" data-test="household-tracking-mode-{{ $mode->value }}" />
                        @endforeach
                    </flux:radio.group>

                    <p class="-mt-3 text-sm text-muted" data-test="household-tracking-mode-note">
                        {{ __('Recorded starts today: earlier charges are not added. Switching back to Projected keeps the payments you already confirmed and adds no new ones.') }}
                    </p>

                    <div class="flex items-center gap-4">
                        <flux:button variant="primary" type="submit" data-test="household-save-button">
                            {{ __('Save') }}
                        </flux:button>

                        <x-status-message :message="$status" />
                    </div>
                </form>
            @else
                <dl class="space-y-4">
                    <div>
                        <dt class="text-sm text-muted">{{ __('Household name') }}</dt>
                        <dd class="font-medium">{{ $household->name }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted">{{ __('Main currency') }}</dt>
                        <dd class="font-medium">{{ $household->main_currency }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted">{{ __('Time zone') }}</dt>
                        <dd class="font-medium">{{ $household->timezone }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted">{{ __('Remind me X days before') }}</dt>
                        <dd class="font-medium">{{ $household->reminderLeadDays() }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted">{{ __('How do you track payments?') }}</dt>
                        <dd class="font-medium" data-test="household-tracking-mode-value">{{ $household->tracking_mode->label() }}</dd>
                    </div>
                </dl>
            @endif
        </div>
    </x-pages::households.layout>
</section>
