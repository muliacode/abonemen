@props(['figures', 'dimension', 'window', 'view', 'formats'])

{{--
    The cost of a window split by Category, Member or Payment method: a table, with a small bar beside each share as a picture of
    the same numbers. The bar is never the only place a figure is written.
--}}
@php
    $rows = $figures->breakdown($dimension, $window, $view);
    $total = $figures->amount($figures->total($window), $view);
@endphp

<div data-test="statistics-breakdown" data-dimension="{{ $dimension->value }}">
    <h3 id="breakdown-{{ $dimension->value }}" class="mb-2 text-lg font-semibold">{{ $dimension->heading() }}</h3>

    @if ($rows === [])
        <p class="text-muted" data-test="statistics-breakdown-empty">{{ __('Nothing is charged in this period.') }}</p>
    @else
        <table class="w-full text-start" aria-labelledby="breakdown-{{ $dimension->value }}">
            <thead>
                <tr class="border-b border-zinc-300">
                    <th scope="col" class="py-2 pe-4 text-start font-medium">{{ $dimension->column() }}</th>
                    <th scope="col" class="py-2 pe-4 text-end font-medium">{{ __('Cost') }}</th>
                    <th scope="col" class="py-2 text-start font-medium">{{ __('Share') }}</th>
                </tr>
            </thead>

            <tbody>
                @foreach ($rows as $row)
                    @php
                        $amount = $figures->amount($row->cost, $view);
                        $share = $total->minor > 0 ? $amount->minor / $total->minor * 100 : 0;
                    @endphp

                    <tr class="border-b border-zinc-200" data-test="statistics-row" data-minor="{{ $amount->minor }}">
                        <th scope="row" class="break-words py-3 pe-4 text-start font-normal">{{ $row->label }}</th>
                        <td class="py-3 pe-4 text-end tabular-nums">
                            <x-statistics-cost :figures="$figures" :tally="$row->cost" :view="$view" :formats="$formats" />
                        </td>
                        <td class="py-3">
                            <div class="flex items-center gap-3">
                                {{-- A picture of the share: the number beside it says the same. --}}
                                <svg class="h-3 w-24 shrink-0" viewBox="0 0 100 12" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                                    <rect width="100" height="12" class="fill-accent-wash" />
                                    <rect width="{{ max($share > 0 ? 1 : 0, round($share, 1)) }}" height="12" class="fill-accent" />
                                </svg>

                                <span class="tabular-nums">{{ $share > 0 && $share < 1 ? __('Under 1%') : $formats->number((int) round($share)).'%' }}</span>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
