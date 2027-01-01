<?php

use App\Actions\Payments\ConfirmPayment;
use App\Data\NeedsActionItem;
use App\Enums\NeedsActionKind;
use App\Exceptions\PaymentException;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Support\NeedsAction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Needs your attention": the few things a Household should act on, each with one button, and nothing at all when there is
 * nothing to do.
 *
 * What belongs on the list is decided by NeedsAction, over the Subscriptions and Payments the person may read. The one thing
 * this changes is an overdue Payment, which can be marked Paid or Skipped where it stands (ConfirmPayment, for whoever may
 * confirm that Subscription's Payments), so that a late charge is one tap from the first screen.
 */
new class extends Component
{
    /**
     * The most overdue-Payment lines shown, so that a long neglect does not bury the rest. What is left is one line that
     * leads to the "To confirm" page.
     */
    private const OVERDUE_LINES = 5;

    #[Locked]
    public Household $household;

    public ?string $status = null;

    public function mount(Household $household): void
    {
        Gate::authorize('viewAny', [Subscription::class, $household]);

        $this->household = $household;
    }

    /**
     * @return list<NeedsActionItem>
     */
    #[Computed]
    public function items(): array
    {
        return app(NeedsAction::class)->forUser(Auth::user(), $this->household);
    }

    /**
     * The items to show: all of them, with the overdue-Payment lines cut after the first few.
     *
     * @return list<NeedsActionItem>
     */
    #[Computed]
    public function shown(): array
    {
        $overdue = 0;
        $shown = [];

        foreach ($this->items as $item) {
            if ($item->kind !== NeedsActionKind::PaymentOverdue || ++$overdue <= self::OVERDUE_LINES) {
                $shown[] = $item;
            }
        }

        return $shown;
    }

    /**
     * How many overdue Payments are left out of the shown lines.
     */
    #[Computed]
    public function hiddenPayments(): int
    {
        $overdue = array_filter($this->items, fn (NeedsActionItem $item) => $item->kind === NeedsActionKind::PaymentOverdue);

        return array_sum(array_map(fn (NeedsActionItem $item) => count($item->payments), array_slice($overdue, self::OVERDUE_LINES)));
    }

    /**
     * Whether the person may confirm the Subscription's Payments, which is what decides if the buttons are there.
     */
    public function canConfirm(Subscription $subscription): bool
    {
        return Auth::user()->can('confirmPayment', $subscription);
    }

    /**
     * Mark an overdue Payment as Paid with its scheduled price: the one tap.
     */
    public function pay(int $payment, ConfirmPayment $confirm): void
    {
        $model = $this->payment($payment);

        $this->settle(fn () => $confirm->paid($model), __('Marked as paid.'));
    }

    public function skip(int $payment, ConfirmPayment $confirm): void
    {
        $model = $this->payment($payment);

        $this->settle(fn () => $confirm->skip($model), __('Skipped.'));
    }

    /**
     * Get the Payment, when the person may confirm it. Anything else is not found or refused, as on the "To confirm" page.
     */
    private function payment(int $id): Payment
    {
        $payment = Payment::query()
            ->where('household_id', $this->household->id)
            ->readableBy(Auth::user(), $this->household)
            ->with('subscription.prices')
            ->findOrFail($id);

        Gate::authorize('view', $payment->subscription);
        Gate::authorize('confirmPayment', $payment->subscription);

        return $payment;
    }

    private function settle(Closure $move, string $message): void
    {
        try {
            $move();
            $this->status = $message;
        } catch (PaymentException $exception) {
            // Someone settled it a moment ago: the list below shows how it stands now.
            $this->status = $exception->userMessage();
        }

        unset($this->items, $this->shown, $this->hiddenPayments);
    }
}; ?>

{{-- Always one root, as Livewire needs; it holds nothing when there is nothing to do. --}}
<div>
    @if ($this->shown !== [] || filled($status))
        <section aria-labelledby="needs-action-heading" class="mb-10" data-test="needs-action">
            <h2 id="needs-action-heading" class="mb-4 text-xl font-semibold">{{ __('Needs your attention') }}</h2>

            {{-- Only when there is something to say, so that the page has no empty gap (see docs/accessibility.md). --}}
            @if (filled($status))
                <x-status-message :message="$status" class="mb-3" wire:key="needs-action-status-{{ md5($status) }}" x-data x-init="$nextTick(() => $el.focus())" />
            @endif

            @if ($this->shown !== [])
                <ul class="divide-y divide-zinc-300 rounded-xl border border-zinc-300 bg-surface" aria-labelledby="needs-action-heading">
                    @foreach ($this->shown as $item)
                        @php
                            $overdue = $item->kind === NeedsActionKind::PaymentOverdue;
                            $canConfirm = $overdue && $this->canConfirm($item->subscription);
                            $confirmHere = $canConfirm && count($item->payments) === 1;
                        @endphp

                        <li wire:key="needs-action-{{ $item->subscription->id }}-{{ $item->kind->value }}" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 p-4" data-test="needs-action-item" data-kind="{{ $item->kind->value }}">
                            <div class="min-w-0 flex-1 basis-64">
                                <h3 class="break-words text-base font-semibold">{{ $item->subscription->name }}</h3>
                                <p class="max-w-prose text-muted" data-test="needs-action-reason">{{ $item->reason() }}</p>
                            </div>

                            @if ($confirmHere)
                                {{-- One tap says it went through; skipping is the quieter way out. --}}
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:button variant="primary" wire:click="pay({{ $item->payments[0]->id }})" data-test="needs-action-pay">{{ __('Mark as paid') }}<span class="sr-only"> {{ $item->subscription->name }}</span></flux:button>
                                    <flux:button wire:click="skip({{ $item->payments[0]->id }})" data-test="needs-action-skip">{{ __('Skip') }}<span class="sr-only"> {{ $item->subscription->name }}</span></flux:button>
                                </div>
                            @elseif ($canConfirm)
                                <flux:button variant="primary" :href="route('payments.index', $household)" wire:navigate data-test="needs-action-review">{{ __('Review payments') }}<span class="sr-only"> {{ $item->subscription->name }}</span></flux:button>
                            @else
                                <flux:button :href="route('subscriptions.show', [$household, $item->subscription->id])" wire:navigate data-test="needs-action-open">{{ __('Open Subscription') }}<span class="sr-only"> {{ $item->subscription->name }}</span></flux:button>
                            @endif
                        </li>
                    @endforeach

                    @if ($this->hiddenPayments > 0)
                        <li class="p-4" data-test="needs-action-more">
                            <a href="{{ route('payments.index', $household) }}" wire:navigate class="font-medium text-accent underline">{{ trans_choice('And :count more payment to confirm|And :count more payments to confirm', $this->hiddenPayments) }}</a>
                        </li>
                    @endif
                </ul>
            @endif
        </section>
    @endif
</div>
