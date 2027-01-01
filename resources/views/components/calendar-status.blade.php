@props(['payment'])

{{--
    The state of a stored Payment on the calendar (Due, Paid, Skipped, or Overdue when it is Due on a day that has passed), with its
    icon and its word, so that it is never told by colour alone. A payment that is only calculated has none.
--}}
@if ($payment->status !== null)
    <span {{ $attributes->class(['flex items-center gap-1 text-sm', 'font-medium text-warning' => $payment->overdue, 'text-muted' => ! $payment->overdue]) }} data-test="calendar-status">
        <flux:icon :name="$payment->overdue ? 'exclamation-triangle' : $payment->status->icon()" variant="mini" class="shrink-0" />
        {{ $payment->overdue ? __('Overdue') : $payment->status->label() }}
    </span>
@endif
