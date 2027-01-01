<?php

use App\Actions\Payments\ConfirmPayment;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentException;
use App\Export\Amount;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Rules\SubscriptionRules;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Payments in Recorded mode, with what to do with each: "Mark as paid" in one tap, "Skip", and a way to type the amount that
 * was really charged. With a Subscription it lists all of that Subscription's Payments; without one it is the Household's
 * "To confirm" list, the Due Payments of everything the person may read, the oldest first.
 *
 * It decides nothing about money or status: ConfirmPayment moves a Payment, and the Subscription's permission to change it
 * says who may (SubscriptionPolicy::confirmPayment), so a Viewer reads the list without any button.
 */
new class extends Component {
    /**
     * The most Payments shown at once. What is left shows up as these are confirmed.
     */
    private const LIMIT = 100;

    #[Locked]
    public Household $household;

    /**
     * The Subscription whose Payments are listed, or null for the Household's Due Payments.
     */
    #[Locked]
    public ?int $subscriptionId = null;

    /**
     * The Payment the "different amount" dialog is about.
     */
    #[Locked]
    public ?int $editing = null;

    public string $amount = '';

    public ?string $status = null;

    public function mount(Household $household, ?int $subscription = null): void
    {
        $this->household = $household;

        if ($subscription !== null) {
            $model = $household->subscriptions()->readableBy(Auth::user(), $household)->findOrFail($subscription);
            $this->subscriptionId = $model->id;
            Gate::authorize('view', $model);

            return;
        }

        Gate::authorize('viewAny', [Subscription::class, $household]);
    }

    /**
     * Mark a Due Payment as Paid with its scheduled price: the one tap.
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
     * Put a Paid or Skipped Payment back to Due, to undo a tap.
     */
    public function reopen(int $payment, ConfirmPayment $confirm): void
    {
        $model = $this->payment($payment);

        $this->settle(fn () => $confirm->reopen($model), __('Back to due.'));
    }

    /**
     * Open the dialog to type the amount that was really charged. It starts with what the Payment is worth now.
     */
    public function edit(int $payment): void
    {
        $model = $this->payment($payment);

        $this->resetErrorBag();
        $this->status = null;
        $this->editing = $model->id;
        $this->amount = Amount::decimal(...$this->worth($model));

        Flux::modal('payment-amount')->show();
    }

    /**
     * Mark the Payment as Paid with the typed amount.
     */
    public function savePaid(ConfirmPayment $confirm): void
    {
        $model = $this->payment((int) $this->editing);
        [, $currency] = $this->worth($model);

        $validated = $this->validate(['amount' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($currency) {
            try {
                SubscriptionRules::money((string) $value, $currency);
            } catch (InvalidArgumentException) {
                $fail(__('Enter the amount as a number, such as 9.99, with no more decimals than the currency has.'));
            }
        }]]);

        $this->settle(fn () => $confirm->paid($model, SubscriptionRules::money($validated['amount'], $currency)), __('Marked as paid.'));
    }

    public function updated(): void
    {
        $this->status = null;
    }

    /**
     * The Payments to show, each with what the person may do with it.
     *
     * @return Collection<int, array{id: int, subscriptionId: int, name: string, due: string, amount: string|null, status: PaymentStatus, overdue: bool, canConfirm: bool}>
     */
    #[Computed]
    public function rows(): Collection
    {
        $today = $this->today();
        $user = Auth::user();
        $formats = Formats::current();
        $allowed = [];

        return $this->query()->limit(self::LIMIT)->get()->map(function (Payment $payment) use ($today, $user, $formats, &$allowed) {
            $subscription = $payment->subscription;

            return [
                'id' => $payment->id,
                'subscriptionId' => $subscription->id,
                'name' => $subscription->name,
                'due' => $formats->date($payment->due_on),
                'amount' => $payment->amount()?->format($formats),
                'status' => $payment->status,
                'overdue' => $payment->isOverdueOn($today),
                'canConfirm' => $allowed[$subscription->id] ??= $user->can('confirmPayment', $subscription),
            ];
        });
    }

    /**
     * How many Payments there are beyond the ones shown.
     */
    #[Computed]
    public function hidden(): int
    {
        return max(0, $this->query()->count() - self::LIMIT);
    }

    /**
     * Whether it lists one Subscription's Payments.
     */
    #[Computed]
    public function forOneSubscription(): bool
    {
        return $this->subscriptionId !== null;
    }

    #[Computed]
    public function editingName(): string
    {
        return $this->editing === null ? '' : $this->payment($this->editing)->subscription->name;
    }

    /**
     * The currency the dialog's amount is typed in, for its label.
     */
    #[Computed]
    public function editingCurrency(): string
    {
        return $this->editing === null ? '' : $this->worth($this->payment($this->editing))[1];
    }

    private function today(): CarbonImmutable
    {
        return $this->household->today();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Payment>
     */
    private function query()
    {
        // Read every time, not only when the page opened: a Subscription made Restricted meanwhile drops out of the next update.
        $query = Payment::query()->where('household_id', $this->household->id)->readableBy(Auth::user(), $this->household)->with('subscription.prices');

        if ($this->subscriptionId !== null) {
            return $query->where('subscription_id', $this->subscriptionId)->orderByDesc('due_on')->orderByDesc('id');
        }

        return $query->due()->orderBy('due_on')->orderBy('id');
    }

    /**
     * Get the Payment, when the person may confirm it. Anything else is not found or refused, as for every change.
     */
    private function payment(int $id): Payment
    {
        $payment = Payment::query()
            ->where('household_id', $this->household->id)
            ->readableBy(Auth::user(), $this->household)
            ->when($this->subscriptionId !== null, fn ($query) => $query->where('subscription_id', $this->subscriptionId))
            ->with('subscription.prices')
            ->findOrFail($id);

        Gate::authorize('view', $payment->subscription);
        Gate::authorize('confirmPayment', $payment->subscription);

        return $payment;
    }

    /**
     * What the dialog starts with and the currency it is typed in: the amount paid, or the scheduled price.
     *
     * @return array{int, string}
     */
    private function worth(Payment $payment): array
    {
        $money = $payment->status === PaymentStatus::Paid ? $payment->amount() : $payment->expected();

        return [$money->minor, $money->currency];
    }

    private function settle(Closure $move, string $message): void
    {
        try {
            $move();
        } catch (PaymentException $exception) {
            $this->addError('payments', $exception->userMessage());
            Flux::modal('payment-amount')->close();
            $this->editing = null;
            unset($this->rows, $this->hidden);

            return;
        }

        $this->editing = null;
        $this->amount = '';
        $this->status = $message;

        Flux::modal('payment-amount')->close();

        unset($this->rows, $this->hidden);
    }
}; ?>

<section @class(['mt-10' => $this->forOneSubscription]) aria-labelledby="payments-heading" data-test="payments-list">
    <div class="mb-4">
        {{-- On the "To confirm" page the page heading already says it. --}}
        <h2 id="payments-heading" @class(['text-lg font-semibold text-ink', 'sr-only' => ! $this->forOneSubscription])>{{ $this->forOneSubscription ? __('Payments') : __('To confirm') }}</h2>
    </div>

    <x-error-summary :only="['payments']" />

    @if ($this->rows->isEmpty())
        <p class="rounded-xl border border-zinc-300 bg-surface p-4 text-muted" data-test="payments-empty">
            {{ $this->forOneSubscription ? __('No payments yet. Each charge shows up here on the day it is due.') : __('Nothing to confirm. You are up to date.') }}
        </p>
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-300 bg-surface">
            <table class="w-full text-start" data-test="payments-table">
                <caption class="sr-only">{{ $this->forOneSubscription ? __('The payments of this Subscription, newest first') : __('Payments that are due, oldest first') }}</caption>

                <thead class="border-b border-zinc-300 text-sm text-muted">
                    <tr>
                        <th scope="col" class="p-4 text-start font-normal">{{ __('Due on') }}</th>
                        @unless ($this->forOneSubscription)
                            <th scope="col" class="p-4 text-start font-normal">{{ __('Subscription') }}</th>
                        @endunless
                        <th scope="col" class="p-4 text-start font-normal">{{ __('Amount') }}</th>
                        <th scope="col" class="p-4 text-start font-normal">{{ __('Status') }}</th>
                        <th scope="col" class="p-4 text-start font-normal"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-zinc-300">
                    @foreach ($this->rows as $row)
                        <tr wire:key="payment-{{ $row['id'] }}" data-test="payment-row">
                            <th scope="row" class="p-4 text-start font-medium tabular-nums">{{ $row['due'] }}</th>

                            @unless ($this->forOneSubscription)
                                <td class="p-4 font-medium">
                                    <a href="{{ route('subscriptions.show', [$household, $row['subscriptionId']]) }}" wire:navigate class="text-accent underline">{{ $row['name'] }}</a>
                                </td>
                            @endunless

                            <td class="p-4 font-medium whitespace-nowrap tabular-nums" data-test="payment-amount">{{ $row['amount'] ?? '–' }}</td>

                            {{-- A word and an icon, never a colour alone. --}}
                            <td class="p-4 text-sm" data-test="payment-status">
                                <span @class(['inline-flex items-center gap-1 font-medium', 'text-warning' => $row['overdue'], 'text-success' => $row['status'] === PaymentStatus::Paid])>
                                    <flux:icon :name="$row['overdue'] ? 'exclamation-triangle' : $row['status']->icon()" variant="mini" class="shrink-0" />
                                    {{ $row['overdue'] ? __('Overdue') : $row['status']->label() }}
                                </span>
                            </td>

                            <td class="p-4">
                                @if ($row['canConfirm'])
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($row['status'] === PaymentStatus::Due)
                                            <flux:button variant="primary" wire:click="pay({{ $row['id'] }})" data-test="payment-pay">{{ __('Mark as paid') }}<span class="sr-only"> {{ $row['name'] }}, {{ $row['due'] }}</span></flux:button>
                                            <flux:button wire:click="edit({{ $row['id'] }})" data-test="payment-edit">{{ __('Paid a different amount') }}<span class="sr-only"> {{ $row['name'] }}, {{ $row['due'] }}</span></flux:button>
                                            <flux:button wire:click="skip({{ $row['id'] }})" data-test="payment-skip">{{ __('Skip') }}<span class="sr-only"> {{ $row['name'] }}, {{ $row['due'] }}</span></flux:button>
                                        @elseif ($row['status'] === PaymentStatus::Paid)
                                            <flux:button wire:click="edit({{ $row['id'] }})" data-test="payment-edit">{{ __('Change amount') }}<span class="sr-only"> {{ $row['name'] }}, {{ $row['due'] }}</span></flux:button>
                                            <flux:button variant="subtle" wire:click="reopen({{ $row['id'] }})" data-test="payment-reopen">{{ __('Undo') }}<span class="sr-only"> {{ $row['name'] }}, {{ $row['due'] }}</span></flux:button>
                                        @else
                                            <flux:button variant="subtle" wire:click="reopen({{ $row['id'] }})" data-test="payment-reopen">{{ __('Undo') }}<span class="sr-only"> {{ $row['name'] }}, {{ $row['due'] }}</span></flux:button>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($this->hidden > 0)
            <p class="mt-3 text-sm text-muted" data-test="payments-hidden">{{ __('More payments are waiting. They show up as you confirm these.') }}</p>
        @endif
    @endif

    {{-- Only when there is something to say, so that the page has no empty gap (see docs/accessibility.md). --}}
    @if (filled($status))
        <x-status-message :message="$status" class="mt-3" wire:key="payments-status-{{ md5($status) }}" x-data x-init="$nextTick(() => $el.focus())" />
    @endif

    {{-- Only for someone who can use it: a Viewer reads the list and has no buttons. --}}
    @if ($this->rows->contains('canConfirm', true))
    <flux:modal name="payment-amount" aria-labelledby="payment-amount-heading" :show="$errors->has('amount')" focusable class="max-w-lg">
        <form wire:submit="savePaid" class="space-y-6" data-test="payment-amount-form">
            <x-error-summary :only="['amount']" prefix="payment-" />

            <div>
                <flux:heading id="payment-amount-heading" level="2" size="lg">{{ __('What was charged for :name?', ['name' => $this->editingName]) }}</flux:heading>
                <flux:subheading>{{ __('Type the amount that really left your account, with tax and fees. It is paid in :currency.', ['currency' => $this->editingCurrency]) }}</flux:subheading>
            </div>

            <flux:input id="payment-amount" error:id="payment-error-amount" wire:model="amount" inputmode="decimal" :label="__('Amount paid')" required autocomplete="off" data-test="payment-amount-input" />

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" data-test="payment-amount-save">{{ __('Mark as paid') }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endif
</section>
