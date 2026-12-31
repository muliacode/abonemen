<?php

use App\Data\DashboardFigures;
use App\Models\Household;
use App\Models\Subscription;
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
}; ?>

<section class="w-full">
    <x-page-header :title="__('Dashboard')" :description="__('What the Household pays, and what is coming up.')">
        @if ($this->canCreate && $this->hasSubscriptions)
            <x-slot:actions>
                <flux:button variant="primary" icon="plus" :href="route('subscriptions.create', $household)" wire:navigate data-test="subscription-add-button">{{ __('Add Subscription') }}</flux:button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if (! $this->hasSubscriptions)
        <div class="rounded-xl border border-zinc-300 bg-surface p-6" data-test="dashboard-empty">
            <h2 class="text-lg font-semibold">{{ __('Nothing to show yet') }}</h2>

            <p class="mt-1 max-w-prose text-muted">
                {{ $this->canCreate ? __('Once you add a Subscription, this page shows what it costs and when it is paid.') : __('Nothing has been added to this Household yet.') }}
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
            <section aria-labelledby="costs-heading" data-test="dashboard-costs">
                <h2 id="costs-heading" class="mb-4 text-xl font-semibold">{{ __('What it costs') }}</h2>

                {{-- Recorded mode keeps the figures as they are: calculated, so that they mean the same before and after a switch. --}}
                @if ($household->isRecorded())
                    <p class="-mt-2 mb-4 max-w-prose text-muted" data-test="dashboard-calculated-note">{{ __('These figures are worked out from prices and cycles, not from the payments you confirm.') }}</p>
                @endif

                @if ($totals === [])
                    <p class="rounded-xl border border-zinc-300 bg-surface p-6 text-muted" data-test="dashboard-no-costs">{{ __('Nothing is costing money right now.') }}</p>
                @else
                    <div class="grid gap-5 md:grid-cols-2">
                        @foreach ($totals as $total)
                            <div class="rounded-xl border border-zinc-300 bg-surface p-6" data-test="dashboard-total" data-currency="{{ $total->currency }}">
                                @if (count($totals) > 1)
                                    <h3 class="mb-3 text-lg font-semibold">{{ __('Costs in :currency', ['currency' => $total->currency]) }}</h3>
                                @endif

                                <p class="text-2xl font-semibold tabular-nums" data-test="dashboard-monthly">{{ __('About :amount a month', ['amount' => $total->monthlyEquivalent->format($formats)]) }}</p>
                                <p class="mt-1 max-w-prose text-muted">{{ __('Adds up what is paid in :currency, with yearly costs spread over 12 months. Cancelled Subscriptions count until they end; Paused Subscriptions and Trials do not.', ['currency' => $total->currency]) }}</p>

                                <p class="mt-6 text-xl font-semibold tabular-nums" data-test="dashboard-due-this-month">{{ __('This month you\'ll pay :amount', ['amount' => $total->dueThisMonth->format($formats)]) }}</p>
                                <p class="mt-1 max-w-prose text-muted">{{ __('What is charged from :first to :last, as the payments fall.', ['first' => $formats->date($today->startOfMonth(), withYear: false), 'last' => $formats->date($today->endOfMonth())]) }}</p>
                            </div>
                        @endforeach
                    </div>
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
                <p class="mb-4 mt-1 text-muted">{{ __('The next payment of each Subscription in the next :days days.', ['days' => SubscriptionTotals::COMING_UP_DAYS]) }}</p>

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
                                        {{ $payment->subscription->renews_automatically ? '' : __('Renew by').': ' }}<time datetime="{{ $payment->date->format('Y-m-d') }}">{{ $payment->date->isoFormat($payment->date->year === $today->year ? 'dddd D MMMM' : 'dddd D MMMM YYYY') }}</time>@if ($payment->date->format('Y-m-d') === $today->format('Y-m-d')) · {{ __('today') }}@endif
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
