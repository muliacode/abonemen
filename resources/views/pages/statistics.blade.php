<?php

use App\Data\StatisticsFigures;
use App\Enums\StatisticsWindow;
use App\Models\Household;
use App\Models\Subscription;
use App\Support\HouseholdStatistics;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Where the money goes: the cost by Category, Member and Payment method, and the cost by month for the last 12 months and the next 12.
 *
 * It only reads. HouseholdStatistics makes every figure from the Subscriptions the person may read (so a hidden one moves nothing),
 * Statistics decides what counts (ADR 0032), and the page prints it. Everything is in a table; the charts only draw the same numbers.
 * The choices (which currency, which twelve months) are plain links, so the page works without scripts and can be shared.
 */
new #[Title('Statistics')] class extends Component
{
    #[Locked]
    public Household $household;

    /**
     * A currency code, or "converted" for everything in the main currency. Anything else falls back to the default.
     */
    #[Url]
    public string $view = '';

    /**
     * Which twelve months the breakdowns cover: "past" or "next".
     */
    #[Url]
    public string $period = 'past';

    public function mount(Household $current_household): void
    {
        Gate::authorize('viewAny', [Subscription::class, $current_household]);

        $this->household = $current_household;
    }

    #[Computed]
    public function today(): CarbonImmutable
    {
        return $this->household->today();
    }

    #[Computed]
    public function hasSubscriptions(): bool
    {
        return Subscription::query()->readableBy(Auth::user(), $this->household)->exists();
    }

    #[Computed]
    public function figures(): StatisticsFigures
    {
        return app(HouseholdStatistics::class)->for(Auth::user(), $this->household, $this->today);
    }

    #[Computed]
    public function window(): StatisticsWindow
    {
        return StatisticsWindow::tryFrom($this->period) ?? StatisticsWindow::Past;
    }

    /**
     * The view that is read: the one asked for when it exists, else the default.
     */
    #[Computed]
    public function currentView(): ?string
    {
        return in_array($this->view, $this->figures->views(), true) ? $this->view : $this->figures->defaultView();
    }
}; ?>

<section class="w-full" data-test="statistics">
    <x-page-header :title="__('Statistics')" :description="__('Where the money goes.')" />

    <p class="-mt-4 mb-6 max-w-prose text-sm text-muted" data-test="statistics-scope">{{ __('Based on the subscriptions you can see.') }}</p>

    @if (! $this->hasSubscriptions)
        <div class="rounded-xl border border-zinc-300 bg-surface p-6" data-test="statistics-empty">
            <h2 class="text-lg font-semibold">{{ __('Nothing to show yet') }}</h2>

            <p class="mt-1 max-w-prose text-muted">
                {{ Gate::allows('create', [Subscription::class, $household]) ? __('Once you add a Subscription, this page shows where the money goes.') : (Gate::allows('viewEverything', [Subscription::class, $household]) ? __('Nothing has been added to this Household yet.') : __('There is nothing here that you can see yet.')) }}
            </p>
        </div>
    @else
        @php
            $figures = $this->figures;
            $view = $this->currentView;
            $window = $this->window;
            $formats = \App\ValueObjects\Formats::current();
            $converted = $view === \App\Data\StatisticsFigures::CONVERTED;
        @endphp

        @if ($view === null)
            <p class="rounded-xl border border-zinc-300 bg-surface p-6 text-muted" data-test="statistics-no-costs">{{ __('No payments fall in these 24 months.') }}</p>
        @else
            <div class="space-y-10">
                {{-- What the figures are made of, said once in words. --}}
                <p class="max-w-prose text-muted" data-test="statistics-basis">
                    @if ($figures->recordedSince)
                        {{ __('From :date the figures use the payments you confirmed. Before that, and for the months ahead, they are calculated from prices and cycles. A month with both is marked "Recorded and calculated".', ['date' => $formats->date($figures->recordedSince)]) }}
                    @else
                        {{ __('All figures are calculated from prices and cycles.') }}
                    @endif
                </p>

                @if (count($figures->views()) > 1)
                    <div role="group" aria-labelledby="statistics-view-label" data-test="statistics-views">
                        <p id="statistics-view-label" class="mb-2 font-medium">{{ __('Show amounts in') }}</p>

                        <div class="flex flex-wrap gap-2">
                            @foreach ($figures->views() as $choice)
                                @php
                                    $current = $choice === $view;
                                @endphp
                                <a
                                    href="{{ route('statistics', ['current_household' => $household, 'view' => $choice, 'period' => $window->value]) }}"
                                    wire:navigate
                                    @if ($current) aria-current="true" @endif
                                    data-test="statistics-view-{{ $choice }}"
                                    @class([
                                        'inline-flex min-h-11 items-center gap-2 rounded-lg border px-4 font-medium',
                                        'border-accent bg-accent-wash text-accent' => $current,
                                        'border-control text-ink hover:bg-accent-wash' => ! $current,
                                    ])
                                >
                                    @if ($current)
                                        <flux:icon name="check" variant="mini" class="shrink-0" />
                                    @endif

                                    {{ $choice === \App\Data\StatisticsFigures::CONVERTED ? __('Everything in :currency', ['currency' => $household->main_currency]) : $choice }}
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($converted)
                    <div class="max-w-prose space-y-2 text-muted" data-test="statistics-converted">
                        <p>
                            @if ($figures->rateFrom === null)
                                {{ __('Every amount is in :currency already, so nothing was converted.', ['currency' => $household->main_currency]) }}
                            @elseif ($figures->rateFrom->equalTo($figures->rateTo))
                                {{ __('Converted into :currency at the ECB rates of :date.', ['currency' => $household->main_currency, 'date' => $formats->date($figures->rateFrom)]) }}
                            @else
                                {{ __('Each payment is converted into :currency at the ECB rate of its own day, with rates from :from to :to. A payment still to come uses today\'s rate.', ['currency' => $household->main_currency, 'from' => $formats->date($figures->rateFrom), 'to' => $formats->date($figures->rateTo)]) }}
                            @endif
                        </p>

                        @php

                            $missing = $figures->total()->missing();

                        @endphp
                        @if ($missing !== [])
                            <p data-test="statistics-unconverted">{{ __('There is no exchange rate for :currencies on some days, so those amounts are not in the figures below. Choose the currency above to see them.', ['currencies' => implode(', ', $missing)]) }}</p>
                        @endif
                    </div>
                @endif

                {{-- Where the money goes: one window, three ways to split it. --}}
                <section aria-labelledby="where-heading" data-test="statistics-breakdowns">
                    <h2 id="where-heading" class="text-xl font-semibold">{{ __('Where the money goes') }}</h2>

                    <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="{{ __('Period') }}" data-test="statistics-periods">
                        @foreach (\App\Enums\StatisticsWindow::cases() as $choice)
                            @php
                                $current = $choice === $window;
                            @endphp
                            <a
                                href="{{ route('statistics', ['current_household' => $household, 'view' => $view, 'period' => $choice->value]) }}"
                                wire:navigate
                                @if ($current) aria-current="true" @endif
                                data-test="statistics-period-{{ $choice->value }}"
                                @class([
                                    'inline-flex min-h-11 items-center gap-2 rounded-lg border px-4 font-medium',
                                    'border-accent bg-accent-wash text-accent' => $current,
                                    'border-control text-ink hover:bg-accent-wash' => ! $current,
                                ])
                            >
                                @if ($current)
                                    <flux:icon name="check" variant="mini" class="shrink-0" />
                                @endif

                                {{ $choice->label() }}
                            </a>
                        @endforeach
                    </div>

                    @php
                        $total = $figures->amount($figures->total($window), $view);
                        $basis = $figures->basis($window);
                    @endphp

                    <p class="mt-4 text-lg" data-test="statistics-total" data-total-minor="{{ $total->minor }}">
                        @if ($window === \App\Enums\StatisticsWindow::Past)
                            {{ __('Cost in the last 12 months: :amount, about :monthly a month.', ['amount' => $total->format($formats), 'monthly' => $total->times(1, 12)->format($formats)]) }}
                        @else
                            {{ __('Expected cost in the next 12 months: :amount, about :monthly a month.', ['amount' => $total->format($formats), 'monthly' => $total->times(1, 12)->format($formats)]) }}
                        @endif
                    </p>

                    @if ($basis !== \App\Enums\StatisticsBasis::Calculated || $figures->recordedSince)
                        <p class="mt-1 max-w-prose text-muted" data-test="statistics-window-basis" data-basis="{{ $basis->value }}">
                            @if ($basis === \App\Enums\StatisticsBasis::Mixed)
                                {{ __('This period mixes recorded and calculated figures.') }}
                            @elseif ($basis === \App\Enums\StatisticsBasis::Recorded)
                                {{ __('This period is made of recorded payments.') }}
                            @else
                                {{ __('This period is calculated from prices and cycles.') }}
                            @endif
                        </p>
                    @endif

                    @if ($converted && ($missing = $figures->total($window)->missing()))
                        <p class="mt-1 max-w-prose text-muted">{{ __('Not counting :currencies: there is no exchange rate for it.', ['currencies' => implode(', ', $missing)]) }}</p>
                    @endif

                    <div class="mt-6 grid gap-8 xl:grid-cols-2">
                        @foreach (\App\Enums\StatisticsDimension::cases() as $dimension)
                            <x-statistics-breakdown :figures="$figures" :dimension="$dimension" :window="$window" :view="$view" :formats="$formats" />
                        @endforeach
                    </div>
                </section>

                <section aria-labelledby="trend-heading" data-test="statistics-trend">
                    <h2 id="trend-heading" class="text-xl font-semibold">{{ __('Cost by month') }}</h2>
                    <p class="mb-4 mt-1 max-w-prose text-muted">{{ __('What is charged in each month, as the payments fall: a yearly plan shows in the month it is paid.') }}</p>

                    <x-statistics-trend :figures="$figures" :view="$view" :formats="$formats" />
                </section>
            </div>
        @endif
    @endif
</section>
