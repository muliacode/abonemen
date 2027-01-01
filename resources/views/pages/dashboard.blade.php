<?php

use App\Data\ConvertedFigures;
use App\Data\DashboardFigures;
use App\Models\Household;
use App\Models\Subscription;
use App\Support\ConvertedTotals;
use App\Support\ExchangeRates;
use App\Support\HouseholdBudgets;
use App\Support\SubscriptionTotals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The default screen: what the Household pays per month, what is charged this month and what is coming up.
 *
 * It only reads: it loads the Subscriptions the person may read and hands them to SubscriptionTotals, which works out
 * every figure (the page decides nothing about what counts). "Today" is the Household's own calendar day.
 */
new #[Title('Dashboard')] class extends Component
{
    #[Locked]
    public Household $household;

    public function mount(Household $current_household): void
    {
        Gate::authorize('viewAny', [Subscription::class, $current_household]);

        $this->household = $current_household;
    }

    #[Computed]
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->household->timezone)->startOfDay();
    }

    #[Computed]
    public function canCreate(): bool
    {
        return Gate::allows('create', [Subscription::class, $this->household]);
    }

    #[Computed]
    public function hasSubscriptions(): bool
    {
        return Subscription::query()->readableBy(Auth::user(), $this->household)->where('household_id', $this->household->id)->exists();
    }

    #[Computed]
    public function figures(): DashboardFigures
    {
        return app(SubscriptionTotals::class)->of(
            Subscription::query()
                ->readableBy(Auth::user(), $this->household)
                ->where('household_id', $this->household->id)
                ->with(['prices', 'holder'])
                ->get(),
            $this->today,
        );
    }

    /**
     * How many of the Budgets the person may see are over and how many are fine, or null when they may see none (so that a
     * Household without Budgets, or a Viewer, sees nothing). Only what the person may see is counted (ADR 0026).
     *
     * @return array{over: int, fine: int}|null
     */
    #[Computed]
    public function budgets(): ?array
    {
        $figures = app(HouseholdBudgets::class)->for(Auth::user(), $this->household, $this->today);

        if ($figures === []) {
            return null;
        }

        $over = count(array_filter($figures, fn ($budget) => $budget->isOver()));

        return ['over' => $over, 'fine' => count($figures) - $over];
    }

    /**
     * The costs in the Household's main currency when exchange rates are on, else null. It only reads the stored rates: a page
     * never asks the rate service for anything (ADR 0023).
     */
    #[Computed]
    public function converted(): ?ConvertedFigures
    {
        $rates = app(ExchangeRates::class);

        if (! $rates->areOn()) {
            return null;
        }

        $totals = $this->figures->totals;
        $main = $this->household->main_currency;
        $book = $rates->bookFor([...array_map(fn ($total) => $total->currency, $totals), $main], $this->today);

        return app(ConvertedTotals::class)->of($totals, $main, $book, $this->today);
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('Dashboard')" :description="__('What the Household pays, and what is coming up.')">
        @if ($this->canCreate && $this->hasSubscriptions)
            <x-slot:actions>
                <flux:button variant="primary" icon="plus" :href="route('subscriptions.create', $household)" wire:navigate data-test="subscription-add-button">{{ __('Add Subscription') }}</flux:button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-visibility-note :household="$household" />

    @if (! $this->hasSubscriptions)
        <div class="rounded-xl border border-zinc-300 bg-surface p-6" data-test="dashboard-empty">
            <h2 class="text-lg font-semibold">{{ __('Nothing to show yet') }}</h2>

            <p class="mt-1 max-w-prose text-muted">
                {{ $this->canCreate ? __('Once you add a Subscription, this page shows what it costs and when it is paid.') : (Gate::allows('viewEverything', [Subscription::class, $household]) ? __('Nothing has been added to this Household yet.') : __('There is nothing here that you can see yet.')) }}
            </p>

            @if ($this->canCreate)
                <flux:button class="mt-4" variant="primary" icon="plus" :href="route('subscriptions.create', $household)" wire:navigate data-test="dashboard-add-first">{{ __('Add your first subscription') }}</flux:button>
            @endif
        </div>
    @else
        @php
            $formats = \App\ValueObjects\Formats::current();
            $today = $this->today;
            $totals = $this->figures->totals;
        @endphp

        <livewire:needs-action :household="$household" />

        <div class="space-y-10">
            {{-- One line, only for whoever may see a Budget (so it always leads to a page they can open). --}}
            @if ($this->budgets)
                @php
                    $budgets = $this->budgets;
                @endphp

                <p data-test="dashboard-budgets" data-over="{{ $budgets['over'] }}" data-fine="{{ $budgets['fine'] }}">
                    <a href="{{ route('households.budgets', $household) }}" wire:navigate class="inline-flex min-h-11 items-center gap-2 font-medium underline-offset-2 hover:underline @if ($budgets['over'] > 0) text-danger @else text-ink @endif">
                        @if ($budgets['over'] > 0)
                            <flux:icon name="exclamation-triangle" variant="mini" class="shrink-0" />
                        @endif

                        @if ($budgets['over'] > 0 && $budgets['fine'] > 0)
                            {{ __('Budgets: :over over, :fine fine', ['over' => $budgets['over'], 'fine' => $budgets['fine']]) }}
                        @elseif ($budgets['over'] > 0)
                            {{ __('Budgets: :over over', ['over' => $budgets['over']]) }}
                        @else
                            {{ __('Budgets: :fine fine', ['fine' => $budgets['fine']]) }}
                        @endif
                    </a>
                </p>
            @endif

            <section aria-labelledby="costs-heading" data-test="dashboard-costs">
                <h2 id="costs-heading" class="mb-4 text-xl font-semibold">{{ __('What it costs') }}</h2>

                {{-- Recorded mode keeps the figures as they are: calculated, so that they mean the same before and after a switch. --}}
                @if ($household->isRecorded())
                    <p class="-mt-2 mb-4 max-w-prose text-muted" data-test="dashboard-calculated-note">{{ __('These figures are worked out from prices and cycles, not from the payments you confirm.') }}</p>
                @endif

                @if ($totals === [])
                    <p class="rounded-xl border border-zinc-300 bg-surface p-6 text-muted" data-test="dashboard-no-costs">{{ __('Nothing is costing money right now.') }}</p>
                @else
                    @php
                        $converted = $this->converted;
                        $rateDate = $converted?->rateDate;
                    @endphp

                    @if ($converted?->total)
                        {{-- One total in the main currency, with the amounts per currency one click away. --}}
                        <div class="rounded-xl border border-zinc-300 bg-surface p-6" data-test="dashboard-converted" data-currency="{{ $converted->total->currency }}">
                            <h3 class="mb-3 text-lg font-semibold">{{ __('Everything in :currency', ['currency' => $converted->total->currency]) }}</h3>

                            <p class="text-2xl font-semibold tabular-nums" data-test="dashboard-monthly">{{ __('About :amount a month', ['amount' => $converted->total->monthlyEquivalent->format($formats)]) }}</p>
                            <p class="mt-1 max-w-prose text-muted">{{ __('Adds up every currency, converted into :currency, with yearly costs spread over 12 months. Cancelled Subscriptions count until they end; Paused Subscriptions and Trials do not.', ['currency' => $converted->total->currency]) }}</p>

                            <p class="mt-6 text-xl font-semibold tabular-nums" data-test="dashboard-due-this-month">{{ __('This month you\'ll pay :amount', ['amount' => $converted->total->dueThisMonth->format($formats)]) }}</p>
                            <p class="mt-1 max-w-prose text-muted">{{ __('What is charged from :first to :last, as the payments fall.', ['first' => $formats->date($today->startOfMonth(), withYear: false), 'last' => $formats->date($today->endOfMonth())]) }}</p>

                            <p class="mt-6 max-w-prose text-sm text-muted" data-test="dashboard-rate-date">{{ __('Converted at ECB rates of :date.', ['date' => $formats->date($rateDate, withYear: $rateDate->year !== $today->year)]) }}</p>
                        </div>

                        <details class="mt-5" data-test="dashboard-breakdown">
                            <summary class="cursor-pointer font-medium underline-offset-2 hover:underline">{{ __('Show the amounts in each currency') }}</summary>

                            <x-currency-totals class="mt-4" :totals="$totals" :today="$today" />
                        </details>
                    @else
                        @if ($converted?->unconverted)
                            <p class="mb-4 max-w-prose text-muted" data-test="dashboard-unconverted">{{ __('There is no exchange rate for :currencies, so the amounts stay in each currency.', ['currencies' => implode(', ', $converted->unconverted)]) }}</p>
                        @endif

                        <x-currency-totals :totals="$totals" :today="$today" />
                    @endif
                @endif
            </section>

            @if ($this->figures->willConvert !== [])
                <section aria-labelledby="will-convert-heading" data-test="dashboard-will-convert">
                    <h2 id="will-convert-heading" class="text-xl font-semibold">{{ __('Will start billing') }}</h2>
                    <p class="mb-3 mt-1 max-w-prose text-muted">{{ __('These trials are set to start billing when they end. They are not in the totals above.') }}</p>

                    <ul class="space-y-1 text-muted">
                        @foreach ($this->figures->willConvert as $trial)
                            <li wire:key="will-convert-{{ $trial->subscription->id }}" data-test="dashboard-trial">
                                <a href="{{ route('subscriptions.show', [$household, $trial->subscription->id]) }}" wire:navigate class="font-medium text-ink underline-offset-2 hover:underline">{{ $trial->subscription->name }}</a>:
                                {{ __(':price :cycle, from :date', ['price' => $trial->price->format($formats), 'cycle' => $trial->subscription->cycle()->label(), 'date' => $formats->date($trial->startsOn, withYear: $trial->startsOn->year !== $today->year, weekday: true)]) }}
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section aria-labelledby="coming-up-heading" data-test="dashboard-coming-up">
                <h2 id="coming-up-heading" class="text-xl font-semibold">{{ __('Coming up') }}</h2>
                <p class="mt-1 text-muted">{{ __('The next payment of each Subscription in the next :days days.', ['days' => SubscriptionTotals::COMING_UP_DAYS]) }}</p>
                <p class="mb-4">
                    <a href="{{ route('calendar', $household) }}" wire:navigate class="inline-flex min-h-11 items-center gap-2 font-medium underline-offset-2 hover:underline" data-test="dashboard-calendar-link">
                        <flux:icon name="calendar-days" variant="mini" class="shrink-0" />
                        {{ __('See the whole month in the calendar') }}
                    </a>
                </p>

                @if ($this->figures->comingUp === [])
                    <p class="rounded-xl border border-zinc-300 bg-surface p-6 text-muted" data-test="dashboard-nothing-coming-up">{{ __('Nothing is due in the next :days days.', ['days' => SubscriptionTotals::COMING_UP_DAYS]) }}</p>
                @else
                    <ul class="divide-y divide-zinc-300 rounded-xl border border-zinc-300 bg-surface" aria-labelledby="coming-up-heading">
                        @foreach ($this->figures->comingUp as $payment)
                            <li wire:key="coming-up-{{ $payment->subscription->id }}" class="grid gap-x-6 gap-y-1 p-4 sm:grid-cols-[minmax(0,1fr)_auto]" data-test="dashboard-payment">
                                <div class="min-w-0">
                                    <h3 class="text-base font-semibold">
                                        <a href="{{ route('subscriptions.show', [$household, $payment->subscription->id]) }}" wire:navigate class="break-words underline-offset-2 hover:underline">{{ $payment->subscription->name }}</a>
                                    </h3>
                                    <p class="text-sm text-muted">{{ __('Held by :holder', ['holder' => $payment->subscription->holder->label()]) }}</p>
                                </div>

                                <div class="sm:text-end">
                                    <p class="font-medium tabular-nums">{{ $payment->price->format($formats) }} {{ $payment->subscription->cycle()->label() }}</p>
                                    <p class="text-sm text-muted">
                                        {{ $payment->subscription->renews_automatically ? '' : __('Renew by').': ' }}<time datetime="{{ $payment->date->format('Y-m-d') }}">{{ $formats->date($payment->date, withYear: $payment->date->year !== $today->year, weekday: true) }}</time>@if ($payment->date->format('Y-m-d') === $today->format('Y-m-d')) · {{ __('today') }}@endif
                                    </p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    @endif
</section>
