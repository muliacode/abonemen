<?php

use App\Enums\DateFormat;
use App\Enums\NumberFormat;
use App\Enums\Theme;
use App\Enums\TimeFormat;
use App\Enums\WeekStart;
use App\ValueObjects\Formats;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * How a User wants the app to look and how numbers and dates read for them (ADR 0022).
 *
 * A choice left on "same as my language" is stored as nothing, so the User keeps following their language if they change
 * it. The preview line is written by the same `Formats` the rest of the app reads through, from the choices on the form,
 * so it is right before anything is saved.
 */
new #[Title('Appearance and formats')] class extends Component {
    public string $theme = 'system';

    public string $numberFormat = '';

    public string $dateFormat = '';

    public string $weekStart = '';

    public string $timeFormat = '';

    public ?string $status = null;

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $user = Auth::user();

        $this->theme = ($user->theme ?? Theme::System)->value;
        $this->numberFormat = $user->number_format?->value ?? '';
        $this->dateFormat = $user->date_format?->value ?? '';
        $this->weekStart = $user->week_starts_on?->value ?? '';
        $this->timeFormat = $user->time_format?->value ?? '';
    }

    /**
     * A change that is not saved yet is not a confirmed one.
     */
    public function updated(): void
    {
        $this->status = null;
    }

    /**
     * Save what the signed-in user chose, and show the theme now.
     */
    public function save(): void
    {
        $validated = $this->validate([
            'theme' => ['required', Rule::enum(Theme::class)],
            'numberFormat' => ['nullable', Rule::enum(NumberFormat::class)],
            'dateFormat' => ['nullable', Rule::enum(DateFormat::class)],
            'weekStart' => ['nullable', Rule::enum(WeekStart::class)],
            'timeFormat' => ['nullable', Rule::enum(TimeFormat::class)],
        ]);

        Auth::user()->update([
            'theme' => $validated['theme'],
            'number_format' => filled($validated['numberFormat']) ? $validated['numberFormat'] : null,
            'date_format' => filled($validated['dateFormat']) ? $validated['dateFormat'] : null,
            'week_starts_on' => filled($validated['weekStart']) ? $validated['weekStart'] : null,
            'time_format' => filled($validated['timeFormat']) ? $validated['timeFormat'] : null,
        ]);

        // The page itself was drawn with the old theme: apply the new one without a reload.
        $this->js('$flux.appearance = '.json_encode($validated['theme']));

        $this->status = __('Saved.');
    }

    /**
     * The language the User reads in, which the formats they left alone follow.
     */
    private function locale(): string
    {
        return Auth::user()->locale?->value ?? app()->getLocale();
    }

    /**
     * The formats the form describes right now.
     */
    #[Computed]
    public function formats(): Formats
    {
        return Formats::choosing(
            $this->locale(),
            NumberFormat::tryFrom($this->numberFormat),
            DateFormat::tryFrom($this->dateFormat),
            WeekStart::tryFrom($this->weekStart),
            TimeFormat::tryFrom($this->timeFormat),
        );
    }

    /**
     * An amount, a date and a time written in those formats. The 31st cannot be mistaken for a month.
     */
    #[Computed]
    public function preview(): string
    {
        $moment = CarbonImmutable::parse('2027-01-31 14:30');

        return $this->formats->money(Money::ofMinor(123456, 'EUR')).', '.$this->formats->date($moment).', '.$this->formats->time($moment);
    }

    /**
     * What each choice looks like, in the User's language, for the list it is picked from.
     *
     * @return array<string, array<string, string>>
     */
    #[Computed]
    public function options(): array
    {
        $locale = $this->locale();
        $moment = CarbonImmutable::parse('2027-01-31 14:30');
        $automatic = Formats::automatic($locale);
        $same = fn (string $example) => __('Same as my language').' ('.$example.')';

        // "Same as my language" first, then every choice, each written as it will read.
        $list = fn (array $choices, callable $example) => ['' => $same($example(null))]
            + collect($choices)->mapWithKeys(fn ($choice) => [$choice->value => $example($choice)])->all();

        return [
            'numberFormat' => $list(NumberFormat::cases(), fn (?NumberFormat $format) => Formats::choosing($locale, $format)->number(1234.56, 2)),
            'dateFormat' => $list(DateFormat::cases(), fn (?DateFormat $format) => Formats::choosing($locale, dates: $format)->date($moment)),
            'timeFormat' => $list(TimeFormat::cases(), fn (?TimeFormat $format) => Formats::choosing($locale, time: $format)->time($moment)),
            'weekStart' => $list(WeekStart::cases(), fn (?WeekStart $day) => $automatic->dayName($day ?? $automatic->weekStart)),
        ];
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Appearance and formats')" :subheading="__('Choose how Abonemen looks and how numbers and dates are written for you')">
        <form wire:submit="save" class="space-y-6">
            <x-error-summary />

            <flux:radio.group id="theme" wire:model="theme" :label="__('Theme')" variant="segmented" class="max-sm:h-auto max-sm:flex-col" data-test="theme-choice">
                @foreach (Theme::cases() as $option)
                    <flux:radio :value="$option->value" :icon="$option->icon()">{{ $option->label() }}</flux:radio>
                @endforeach
            </flux:radio.group>

            <flux:heading level="3" size="lg">{{ __('Numbers and dates') }}</flux:heading>

            <flux:select id="numberFormat" wire:model.live="numberFormat" :label="__('Number format')" data-test="number-format-select">
                @foreach ($this->options['numberFormat'] as $value => $example)
                    <flux:select.option :value="$value">{{ $example }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select id="dateFormat" wire:model.live="dateFormat" :label="__('Date format')" data-test="date-format-select">
                @foreach ($this->options['dateFormat'] as $value => $example)
                    <flux:select.option :value="$value">{{ $example }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select id="timeFormat" wire:model.live="timeFormat" :label="__('Time format')" data-test="time-format-select">
                @foreach ($this->options['timeFormat'] as $value => $example)
                    <flux:select.option :value="$value">{{ $example }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select id="weekStart" wire:model.live="weekStart" :label="__('First day of the week')" data-test="week-start-select">
                @foreach ($this->options['weekStart'] as $value => $example)
                    <flux:select.option :value="$value">{{ $example }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="rounded-xl border border-zinc-300 bg-surface p-4">
                <p class="text-muted">{{ __('Preview') }}</p>
                <p class="mt-1 font-medium tabular-nums" aria-live="polite" data-test="format-preview">{{ $this->preview }}</p>
            </div>

            <div class="flex items-center gap-4">
                <flux:button variant="primary" type="submit" data-test="appearance-save-button">
                    {{ __('Save') }}
                </flux:button>

                <x-status-message :message="$status" />
            </div>
        </form>
    </x-pages::settings.layout>
</section>
