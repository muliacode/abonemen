<?php

use App\Data\PlatformTotals;
use App\Support\ByteSize;
use App\Support\PlatformHealth;
use App\ValueObjects\Formats;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Platform health')] class extends Component {
    /**
     * Platform-wide figures only: nothing that is inside a Household (ADR 0003, ADR 0027).
     */
    #[Computed]
    public function totals(): PlatformTotals
    {
        return app(PlatformHealth::class)->totals();
    }

    #[Computed]
    public function formats(): Formats
    {
        return auth()->user()->formats();
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('Platform health')" :description="__('How the platform is doing, in totals. Nothing from inside a Household is shown here.')" />

    <x-admin-nav />

    @php($totals = $this->totals)
    @php($size = fn (?int $bytes): string => $bytes === null ? __('Not available') : ByteSize::label($bytes, $this->formats))

    <table class="w-full max-w-2xl text-start" data-test="health-table">
        <caption class="sr-only">{{ __('Totals for the whole platform') }}</caption>
        <tbody>
            <tr class="border-b border-zinc-200" data-test="health-households">
                <th scope="row" class="w-1/2 py-3 pe-4 text-start align-top font-medium">{{ __('Households') }}</th>
                <td class="py-3">{{ $this->formats->number($totals->households) }}</td>
            </tr>
            <tr class="border-b border-zinc-200" data-test="health-users">
                <th scope="row" class="py-3 pe-4 text-start align-top font-medium">{{ __('Users') }}</th>
                <td class="py-3">{{ $this->formats->number($totals->users) }}</td>
            </tr>
            <tr class="border-b border-zinc-200" data-test="health-subscriptions">
                <th scope="row" class="py-3 pe-4 text-start align-top font-medium">{{ __('Subscriptions') }}</th>
                <td class="py-3">
                    @if ($totals->subscriptions !== null)
                        {{ $this->formats->number($totals->subscriptions) }}
                    @else
                        @php([$from, $to] = $totals->subscriptionsRange)
                        {{ $to === null ? __(':from or more', ['from' => $this->formats->number($from)]) : __(':from to :to', ['from' => $this->formats->number($from), 'to' => $this->formats->number($to)]) }}
                        <p class="text-muted">{{ __('With so few Households an exact total would be one Household\'s own number, so it is shown as a range.') }}</p>
                    @endif
                </td>
            </tr>
            <tr class="border-b border-zinc-200" data-test="health-database">
                <th scope="row" class="py-3 pe-4 text-start align-top font-medium">{{ __('Database size') }}</th>
                <td class="py-3">{{ $size($totals->databaseBytes) }}</td>
            </tr>
            <tr class="border-b border-zinc-200" data-test="health-pictures">
                <th scope="row" class="py-3 pe-4 text-start align-top font-medium">{{ __('Of which logos') }}</th>
                <td class="py-3">
                    {{ $size($totals->pictureBytes) }}
                    <p class="text-muted">{{ __('Logos are kept in the database, not as files on the server. Sizes are rounded.') }}</p>
                </td>
            </tr>
            <tr class="border-b border-zinc-200" data-test="health-failed-jobs">
                <th scope="row" class="py-3 pe-4 text-start align-top font-medium">{{ __('Failed jobs') }}</th>
                <td class="py-3">
                    @if ($totals->failedJobs === null)
                        {{ __('Not kept in the database') }}
                    @elseif ($totals->failedJobs === 0)
                        {{ __('None') }}
                    @else
                        <span class="font-medium text-danger">{{ $this->formats->number($totals->failedJobs) }}</span>
                        <p class="text-muted">{{ __('The latest failed on :moment (UTC).', ['moment' => $this->formats->date($totals->lastFailedAt->utc()).' '.$this->formats->time($totals->lastFailedAt->utc())]) }}</p>
                        <p class="text-muted">{{ __('What the jobs held is not shown, because it can hold a Household\'s data. Look on the server for details.') }}</p>
                    @endif
                </td>
            </tr>
        </tbody>
    </table>

    <p class="mt-6 max-w-2xl text-muted">{{ __('Totals are refreshed every few minutes. How much each Household stores is on the Households page.') }}</p>
</section>
