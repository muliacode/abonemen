@props(['figures', 'view', 'formats'])

{{--
    The cost of each of 24 months: the last 12 (the current month is the last of them) and the next 12. A column chart, and the same
    numbers in a table that carries everything the picture does and more (which months are expected, and what each is based on).

    The chart is drawn here, as SVG, with no script: it is a picture of the table. Next months are hatched and the two halves are
    named, so that nothing depends on colour; a month that mixes recorded and calculated figures is starred.
--}}
@php
    $months = $figures->months();
    $recordedHousehold = $figures->recordedSince !== null;
    $values = array_map(fn ($month) => $figures->amount($month->cost, $view), $months);
    $currency = $values[0]->currency;
    $unit = 10 ** $values[0]->decimals();

    // The top of the scale: the next 1, 2, 5 or 10 (times a power of ten) above the biggest month, so that the gridlines read round.
    $biggest = max(array_map(fn ($value) => $value->minor, $values)) / $unit;
    $scale = 10 ** floor(log10(max($biggest, 0.01)));
    $top = $scale * 10;

    foreach ([1, 2, 5, 10] as $step) {
        if ($step * $scale >= $biggest) {
            $top = $step * $scale;

            break;
        }
    }

    $label = fn (float $value) => $formats->number($value, fmod($value, 1.0) === 0.0 ? 0 : 2);

    // The frame of the drawing: 1 unit is 1 CSS pixel when the chart is at its narrowest, which is also its smallest text (14px).
    $width = 640;
    $height = 300;
    $left = 64;
    $right = 8;
    $above = 44;
    $below = 48;
    $plotHeight = $height - $above - $below;
    $slot = ($width - $left - $right) / count($months);
    $barWidth = $slot * 0.66;
    $floor = $above + $plotHeight;
    $half = intdiv(count($months), 2);
@endphp

<figure data-test="statistics-chart" class="mb-6">
    <div class="overflow-x-auto rounded-xl border border-zinc-300 bg-surface p-3" role="region" tabindex="0" aria-label="{{ __('Chart of the cost by month, scrolls sideways on a narrow screen') }}">
        <svg viewBox="0 0 {{ $width }} {{ $height }}" class="h-auto w-full min-w-[640px] text-accent" role="img" aria-labelledby="trend-title trend-desc" xmlns="http://www.w3.org/2000/svg">
            <title id="trend-title">{{ __('Cost by month in :currency', ['currency' => $currency]) }}</title>
            <desc id="trend-desc">{{ __('Columns show what is charged in each of the last 12 months and the next 12. The same figures are in the table below.') }}</desc>

            <defs>
                <pattern id="trend-hatch" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                    <rect width="6" height="6" class="fill-surface" />
                    <line x1="0" y1="0" x2="0" y2="6" class="stroke-accent" stroke-width="3" />
                </pattern>
            </defs>

            {{-- The scale: three gridlines, each with its value at the left, and what the values are. --}}
            <text x="0" y="16" font-size="14" class="fill-ink">{{ __('Cost per month, in :currency', ['currency' => $currency]) }}</text>

            @foreach ([0, 0.5, 1] as $fraction)
                @php
                    $y = $floor - $plotHeight * $fraction;
                @endphp
                <line x1="{{ $left }}" x2="{{ $width - $right }}" y1="{{ $y }}" y2="{{ $y }}" class="stroke-zinc-300" stroke-width="1" />
                <text x="{{ $left - 8 }}" y="{{ $y + 5 }}" font-size="14" text-anchor="end" class="fill-muted">{{ $label($top * $fraction) }}</text>
            @endforeach

            {{-- The two halves, named, with a line between them. --}}
            <text x="{{ $left + $slot * $half / 2 }}" y="38" font-size="14" text-anchor="middle" class="fill-ink">{{ __('Last 12 months') }}</text>
            <text x="{{ $left + $slot * ($half + $half / 2) }}" y="38" font-size="14" text-anchor="middle" class="fill-ink">{{ __('Next 12 months') }}</text>
            <line x1="{{ $left + $slot * $half }}" x2="{{ $left + $slot * $half }}" y1="{{ $above - 4 }}" y2="{{ $floor }}" class="stroke-muted" stroke-width="1.5" stroke-dasharray="4 4" />

            @foreach ($months as $index => $month)
                @php
                    $value = $values[$index];
                    $barHeight = $value->minor === 0 ? 0 : max(2, $plotHeight * ($value->minor / $unit) / $top);
                    $x = $left + $slot * $index + ($slot - $barWidth) / 2;
                    $centre = $left + $slot * $index + $slot / 2;
                    $mixed = $month->basis === \App\Enums\StatisticsBasis::Mixed;
                @endphp

                @if ($barHeight > 0)
                    @if ($month->isAhead)
                        <rect x="{{ $x }}" y="{{ $floor - $barHeight }}" width="{{ $barWidth }}" height="{{ $barHeight }}" fill="url(#trend-hatch)" class="stroke-accent" stroke-width="1.5" />
                    @else
                        <rect x="{{ $x }}" y="{{ $floor - $barHeight }}" width="{{ $barWidth }}" height="{{ $barHeight }}" class="fill-accent" />
                    @endif

                    @if ($mixed)
                        <text x="{{ $centre }}" y="{{ $floor - $barHeight - 4 }}" font-size="14" text-anchor="middle" class="fill-ink">*</text>
                    @endif
                @endif

                {{-- Every second month is named, with the year under January and under the first month shown. --}}
                @if ($index % 2 === 0)
                    <text x="{{ $centre }}" y="{{ $floor + 20 }}" font-size="14" text-anchor="middle" class="fill-muted">{{ $formats->monthName($month->first) }}</text>

                    @if ($index === 0 || $month->first->month === 1)
                        <text x="{{ $centre }}" y="{{ $floor + 38 }}" font-size="14" text-anchor="middle" class="fill-muted">{{ $month->first->year }}</text>
                    @endif
                @endif
            @endforeach

            <line x1="{{ $left }}" x2="{{ $width - $right }}" y1="{{ $floor }}" y2="{{ $floor }}" class="stroke-muted" stroke-width="1.5" />
        </svg>
    </div>

    <figcaption class="mt-2 max-w-prose text-sm text-muted">
        {{ __('Solid columns are the last 12 months, hatched columns the next 12.') }}
        @if ($recordedHousehold)
            {{ __('A * marks a month that mixes recorded and calculated payments.') }}
        @endif
    </figcaption>
</figure>

<div class="overflow-x-auto">
    <table class="w-full max-w-2xl text-start" data-test="statistics-trend-table">
        <caption class="sr-only">{{ __('Cost by month in :currency', ['currency' => $currency]) }}</caption>

        <thead>
            <tr class="border-b border-zinc-300">
                <th scope="col" class="py-2 pe-4 text-start font-medium">{{ __('Month') }}</th>
                <th scope="col" class="py-2 pe-4 text-end font-medium">{{ __('Cost') }}</th>
                @if ($recordedHousehold)
                    <th scope="col" class="py-2 text-start font-medium">{{ __('Based on') }}</th>
                @endif
            </tr>
        </thead>

        <tbody>
            @foreach ($months as $index => $month)
                <tr class="border-b border-zinc-200" data-test="statistics-month" data-month="{{ $month->first->format('Y-m') }}" data-minor="{{ $values[$index]->minor }}" data-basis="{{ $month->basis->value }}">
                    <th scope="row" class="py-3 pe-4 text-start font-normal">
                        <time datetime="{{ $month->first->format('Y-m') }}">{{ $formats->month($month->first) }}</time>

                        @if ($month->isCurrent)
                            <span class="text-muted">· {{ __('this month') }}</span>
                        @elseif ($month->isAhead)
                            <span class="text-muted">· {{ __('expected') }}</span>
                        @endif
                    </th>
                    <td class="py-3 pe-4 text-end tabular-nums">
                        <x-statistics-cost :figures="$figures" :tally="$month->cost" :view="$view" :formats="$formats" />
                    </td>
                    @if ($recordedHousehold)
                        <td class="py-3">{{ $month->basis->label() }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
