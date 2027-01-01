<?php

use App\Data\CalendarMonth;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Support\PaymentCalendar;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The month calendar: when money leaves, for the Subscriptions the person may read, on the Household's own calendar days.
 *
 * It only reads. It loads what the person may read in two queries for the month (Subscriptions with their prices, and the
 * stored Payments due in it) and hands them to PaymentCalendar, which decides what falls on which day. The same month is
 * drawn twice, as a grid and as a list, so that nobody needs the grid to get everything it says (ADR 0031).
 *
 * The month and the way of looking are in the address (?month=2026-06&view=list), so that a month can be linked to and the
 * Back button goes to the month before.
 */
new #[Title('Calendar')] class extends Component
{
    /**
     * The months that can be asked for. Anything else in the address is read as the current month.
     */
    private const FIRST_YEAR = 2000;

    private const LAST_YEAR = 2100;

    #[Locked]
    public Household $household;

    /**
     * The month shown, as "2026-06"; empty for the current month.
     */
    #[Url(as: 'month', history: true)]
    public string $month = '';

    /**
     * "calendar" (the grid, where there is room for it) or "list".
     */
    #[Url(as: 'view')]
    public string $view = 'calendar';

    /**
     * Open the page for a person who may read the Household's Subscriptions.
     */
    public function mount(Household $current_household): void
    {
        Gate::authorize('viewAny', [Subscription::class, $current_household]);

        $this->household = $current_household;
    }

    /**
     * Go to the month before the one shown.
     */
    public function previousMonth(): void
    {
        $this->goTo($this->firstDay()->subMonthNoOverflow());
    }

    /**
     * Go to the month after the one shown.
     */
    public function nextMonth(): void
    {
        $this->goTo($this->firstDay()->addMonthNoOverflow());
    }

    /**
     * Come back to the Household's current month.
     */
    public function thisMonth(): void
    {
        $this->month = '';
    }

    /**
     * Show the month as the grid or as the list.
     */
    public function show(string $view): void
    {
        $this->view = $view === 'list' ? 'list' : 'calendar';
    }

    /**
     * The Household's own calendar day.
     */
    #[Computed]
    public function today(): CarbonImmutable
    {
        return $this->household->today();
    }

    /**
     * The month laid out, from what the person may read. Read on every request, so that a Subscription that becomes Restricted
     * while the page is open is gone at the next click.
     */
    #[Computed]
    public function calendar(): CalendarMonth
    {
        $user = Auth::user();
        $first = $this->firstDay();

        return app(PaymentCalendar::class)->month(
            Subscription::query()->readableBy($user, $this->household)->with('prices')->get(),
            Payment::query()
                ->where('household_id', $this->household->id)
                ->readableBy($user, $this->household)
                ->whereBetween('due_on', [$first->format('Y-m-d'), $first->endOfMonth()->format('Y-m-d')])
                ->get(),
            $first,
            $this->today,
            Formats::current()->weekStart,
            $this->household->isRecorded() ? $this->household->recorded_since : null,
        );
    }

    /**
     * The first day of the month shown: the one in the address, or else the Household's current month. It is read every time,
     * never kept, so that a button that changes the month is followed at once.
     */
    private function firstDay(): CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $this->month, $parts) && $this->isAskedFor((int) $parts[1])) {
            return CarbonImmutable::parse($this->month.'-01');
        }

        return CarbonImmutable::parse($this->today->format('Y-m-01'));
    }

    private function isAskedFor(int $year): bool
    {
        return $year >= self::FIRST_YEAR && $year <= self::LAST_YEAR;
    }

    /**
     * Move to a month, or stay where we are when it is out of the months that can be asked for.
     */
    private function goTo(CarbonImmutable $month): void
    {
        if (! $this->isAskedFor($month->year)) {
            return;
        }

        $this->month = $month->format('Y-m') === $this->today->format('Y-m') ? '' : $month->format('Y-m');
    }
}; ?>

@php
    $formats = \App\ValueObjects\Formats::current();
    $calendar = $this->calendar;
    $monthName = $formats->monthYear($calendar->first);
    $asList = $this->view === 'list';
    $busyDays = $calendar->busyDays();
    $totals = $calendar->totals();
@endphp

<section class="w-full max-w-6xl">
    <x-page-header :title="__('Calendar')" :description="__('When money leaves, month by month.')" />

    <x-visibility-note :household="$household" />

    <div class="mb-4 flex flex-wrap items-center gap-x-6 gap-y-3" data-test="calendar-controls">
        <div role="group" aria-label="{{ __('Choose the month') }}" class="flex flex-wrap items-center gap-2">
            <flux:button icon="chevron-left" wire:click="previousMonth" data-test="calendar-previous">{{ __('Previous month') }}</flux:button>
            <flux:button wire:click="thisMonth" data-test="calendar-today">{{ __('Today') }}</flux:button>
            <flux:button icon:trailing="chevron-right" wire:click="nextMonth" data-test="calendar-next">{{ __('Next month') }}</flux:button>
        </div>

        {{-- Says the new month when it changes, without moving focus off the button that was pressed. --}}
        <div aria-live="polite" aria-atomic="true" class="min-w-0">
            <h2 class="text-xl font-semibold" data-test="calendar-month">{{ $monthName }}</h2>
        </div>

        {{-- Only where the grid has room. Below that the list is the calendar, so there is nothing to choose. --}}
        <div role="group" aria-label="{{ __('Show the month as') }}" class="hidden gap-2 lg:ms-auto lg:flex">
            <flux:button :icon="$asList ? null : 'check'" wire:click="show('calendar')" aria-pressed="{{ $asList ? 'false' : 'true' }}" data-test="calendar-show-grid">{{ __('Calendar') }}</flux:button>
            <flux:button :icon="$asList ? 'check' : null" wire:click="show('list')" aria-pressed="{{ $asList ? 'true' : 'false' }}" data-test="calendar-show-list">{{ __('List') }}</flux:button>
        </div>
    </div>

    <div class="mb-6 max-w-prose space-y-1" data-test="calendar-summary">
        @if ($totals === [])
            <p class="font-medium" data-test="calendar-total">{{ __('No payments in :month.', ['month' => $monthName]) }}</p>
        @else
            <p class="font-medium tabular-nums" data-test="calendar-total">{{ __('Payments in :month: :amounts', ['month' => $monthName, 'amounts' => $formats->moneys($totals)]) }}</p>
        @endif

        <p class="text-sm text-muted">{{ __('Each amount stays in the currency it is paid in.') }}@if ($household->isRecorded()) {{ __('Payments you have confirmed show as paid or skipped.') }}@endif</p>
    </div>

    {{-- The grid. Where it is hidden it is not in the way of a screen reader or the Tab key; the list below says the same. --}}
    <div @class(['hidden' => $asList, 'hidden lg:block' => ! $asList]) data-test="calendar-grid">
        <table class="w-full table-fixed border-collapse">
            <caption class="sr-only">{{ __('Payments in :month', ['month' => $monthName]) }}</caption>

            <thead>
                <tr>
                    @foreach ($calendar->weeks[0] as $day)
                        <th scope="col" class="border border-zinc-300 bg-surface p-2 text-start text-sm font-semibold">
                            <span aria-hidden="true">{{ $formats->weekdayName($day->date, short: true) }}</span>
                            <span class="sr-only">{{ $formats->weekdayName($day->date) }}</span>
                        </th>
                    @endforeach
                </tr>
            </thead>

            <tbody>
                @foreach ($calendar->weeks as $week)
                    <tr wire:key="week-{{ $week[0]->date->format('Y-m-d') }}">
                        @foreach ($week as $day)
                            @if (! $day->inMonth)
                                <td class="border border-zinc-300 bg-paper"></td>
                            @else
                                <td
                                    wire:key="day-{{ $day->date->format('Y-m-d') }}"
                                    @if ($day->isToday) aria-current="date" @endif
                                    @class(['h-24 min-w-0 p-2 align-top', 'border-2 border-accent bg-accent-wash' => $day->isToday, 'border border-zinc-300 bg-surface' => ! $day->isToday])
                                    data-test="calendar-day"
                                    data-date="{{ $day->date->format('Y-m-d') }}"
                                >
                                    <div class="flex flex-wrap items-baseline gap-x-2">
                                        <time datetime="{{ $day->date->format('Y-m-d') }}" class="font-semibold tabular-nums">
                                            <span aria-hidden="true">{{ $day->date->day }}</span>
                                            <span class="sr-only">{{ $formats->date($day->date, weekday: true) }}</span>
                                        </time>

                                        @if ($day->isToday)
                                            <span class="text-sm font-semibold">{{ __('Today') }}</span>
                                        @endif
                                    </div>

                                    @if ($day->hasContent())
                                        <ul class="mt-1 space-y-2">
                                            @foreach ($day->payments as $payment)
                                                <li class="min-w-0 text-sm" data-test="calendar-payment">
                                                    <a href="{{ route('subscriptions.show', [$household, $payment->subscription->id]) }}" wire:navigate class="inline-block break-words py-1 font-medium underline-offset-2 hover:underline">{{ $payment->subscription->name }}</a>
                                                    @if ($payment->amount)
                                                        <span class="block tabular-nums">{{ $payment->amount->format($formats) }}</span>
                                                    @endif
                                                    <x-calendar-status :payment="$payment" />
                                                </li>
                                            @endforeach

                                            @foreach ($day->markers as $marker)
                                                <li class="min-w-0 text-sm text-muted" data-test="calendar-marker">
                                                    <flux:icon :name="$marker->kind->icon()" variant="mini" class="me-1 inline-block align-text-bottom" />
                                                    <a href="{{ route('subscriptions.show', [$household, $marker->subscription->id]) }}" wire:navigate class="inline-block break-words py-1 underline-offset-2 hover:underline">{{ $marker->subscription->name }}</a>:
                                                    {{ $marker->kind->label() }}@if ($marker->amount), {{ $marker->amount->format($formats) }}@endif
                                                </li>
                                            @endforeach

                                            @if ($day->chargedCount() > 1)
                                                <li class="border-t border-zinc-300 pt-1 text-sm font-medium tabular-nums" data-test="calendar-day-total">{{ __('Total: :amounts', ['amounts' => $formats->moneys($day->totals())]) }}</li>
                                            @endif
                                        </ul>
                                    @endif
                                </td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- The list: the same days, payments and notes, one row each. It is what a small screen shows, and what the List button shows. --}}
    <div @class(['lg:hidden' => ! $asList]) data-test="calendar-list">
        {{-- The table is always here, for a month with nothing in it too, so that it can always be found. --}}
        <table class="w-full border-collapse text-start">
            <caption class="sr-only">{{ __('Payments in :month', ['month' => $monthName]) }}</caption>

            <thead>
                <tr class="border-b border-zinc-300 text-sm">
                    <th scope="col" class="py-2 pe-3 text-start font-semibold">{{ __('Date') }}</th>
                    <th scope="col" class="py-2 pe-3 text-start font-semibold">{{ __('Subscription') }}</th>
                    <th scope="col" class="py-2 text-end font-semibold">{{ __('Amount') }}</th>
                </tr>
            </thead>

            <tbody class="divide-y divide-zinc-300">
                @if ($busyDays === [])
                    <tr data-test="calendar-empty">
                        <td colspan="3" class="py-6 text-muted">{{ __('Nothing is paid or due in :month.', ['month' => $monthName]) }}</td>
                    </tr>
                @endif

                @foreach ($busyDays as $day)
                    @foreach ($day->payments as $payment)
                        <tr wire:key="list-payment-{{ $day->date->format('Y-m-d') }}-{{ $payment->subscription->id }}" data-test="calendar-list-payment">
                            <th scope="row" class="w-1/4 py-3 pe-3 text-start align-top font-medium">
                                <time datetime="{{ $day->date->format('Y-m-d') }}">{{ $formats->date($day->date, withYear: false, weekday: true) }}</time>
                                @if ($day->isToday)
                                    <span class="block text-sm font-semibold">{{ __('Today') }}</span>
                                @endif
                            </th>
                            <td class="min-w-0 py-3 pe-3 align-top">
                                <a href="{{ route('subscriptions.show', [$household, $payment->subscription->id]) }}" wire:navigate class="inline-flex min-h-11 items-center break-words font-medium underline-offset-2 hover:underline">{{ $payment->subscription->name }}</a>
                                <x-calendar-status :payment="$payment" />
                            </td>
                            <td class="whitespace-nowrap py-3 text-end align-top tabular-nums">{{ $payment->amount?->format($formats) }}</td>
                        </tr>
                    @endforeach

                    @foreach ($day->markers as $marker)
                        <tr wire:key="list-marker-{{ $day->date->format('Y-m-d') }}-{{ $marker->subscription->id }}-{{ $marker->kind->value }}" class="text-muted" data-test="calendar-list-marker">
                            <th scope="row" class="w-1/4 py-3 pe-3 text-start align-top font-medium">
                                <time datetime="{{ $day->date->format('Y-m-d') }}">{{ $formats->date($day->date, withYear: false, weekday: true) }}</time>
                            </th>
                            <td class="min-w-0 py-3 pe-3 align-top">
                                <a href="{{ route('subscriptions.show', [$household, $marker->subscription->id]) }}" wire:navigate class="inline-flex min-h-11 items-center break-words font-medium underline-offset-2 hover:underline">{{ $marker->subscription->name }}</a>
                                <span class="block text-sm"><flux:icon :name="$marker->kind->icon()" variant="mini" class="me-1 inline-block align-text-bottom" />{{ $marker->kind->label() }}</span>
                            </td>
                            <td class="whitespace-nowrap py-3 text-end align-top tabular-nums">{{ $marker->amount?->format($formats) }}</td>
                        </tr>
                    @endforeach

                    @if ($day->chargedCount() > 1)
                        <tr wire:key="list-total-{{ $day->date->format('Y-m-d') }}" data-test="calendar-list-day-total">
                            <th scope="row" class="w-1/4 py-3 pe-3 text-start align-top font-medium">
                                <time datetime="{{ $day->date->format('Y-m-d') }}">{{ $formats->date($day->date, withYear: false, weekday: true) }}</time>
                            </th>
                            <td class="py-3 pe-3 align-top font-medium">{{ __('Total for the day') }}</td>
                            <td class="py-3 text-end align-top font-medium tabular-nums">
                                @foreach ($day->totals() as $money)
                                    <span class="block whitespace-nowrap">{{ $money->format($formats) }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>
</section>
