@props(['figures', 'tally', 'view', 'formats'])

{{--
    One cost in the view that is shown. In the converted view a cost that is short of an exchange rate says so under the figure, in
    words, so that it is never read as complete.
--}}
{{ $figures->amount($tally, $view)->format($formats) }}

@if ($view === \App\Data\StatisticsFigures::CONVERTED && ($missing = $tally->missing()))
    <span class="block text-sm text-muted" data-test="statistics-short">{{ __('Not counting :currencies: no exchange rate', ['currencies' => implode(', ', $missing)]) }}</span>
@endif
