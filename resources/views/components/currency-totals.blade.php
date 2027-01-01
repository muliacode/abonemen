@props([
    'totals',
    'today',
])

{{--
    The costs of each currency on their own: the Monthly equivalent and what is due this month, never converted.
    Used as the dashboard's default view and as the breakdown behind a converted total (ADR 0023).
--}}
@php($formats = \App\ValueObjects\Formats::current())

<div {{ $attributes->class('grid gap-5 md:grid-cols-2') }}>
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
