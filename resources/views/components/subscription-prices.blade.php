<?php

use App\Actions\Subscriptions\RecordPriceChange;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\SubscriptionPrice;
use App\Rules\SubscriptionRules;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\Intl\Currencies;

/**
 * A Subscription's price history, and, for whoever may change it, the "Price changed" action: the new price, the day
 * it starts and, only when it is needed, another currency. Everyone who may read the Subscription reads the history.
 */
new class extends Component {
    #[Locked]
    public Household $household;

    #[Locked]
    public int $subscriptionId;

    public string $price = '';

    public string $startsOn = '';

    public bool $changeCurrency = false;

    public string $currency = '';

    public function mount(Household $household, int $subscription): void
    {
        $this->household = $household;
        $this->subscriptionId = $household->subscriptions()->readableBy(Auth::user(), $household)->findOrFail($subscription)->id;

        Gate::authorize('view', $this->model());

        $this->startsOn = $this->today()->format('Y-m-d');
        $this->currency = $this->model()->currency;
    }

    public function record(RecordPriceChange $record): void
    {
        $subscription = $this->model();

        Gate::authorize('update', $subscription);

        // Unless a currency was chosen, the price stays in the currency that is valid on the day it starts.
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $this->startsOn) ?: $this->today();
        $currency = $this->changeCurrency ? $this->currency : $subscription->priceOn($day)->currency;

        $validated = $this->validate([
            'price' => SubscriptionRules::price($currency),
            'startsOn' => SubscriptionRules::priceChangeDate(),
            'currency' => $this->changeCurrency ? SubscriptionRules::currency() : [],
        ]);

        $record->handle($subscription, new DateTimeImmutable($validated['startsOn']), SubscriptionRules::money($validated['price'], $currency));

        session()->flash('confirmation', __('Price changed.'));

        $this->redirectRoute('subscriptions.show', ['current_household' => $this->household->ulid, 'subscription' => $subscription->id], navigate: true);
    }

    #[Computed]
    public function canChange(): bool
    {
        return Gate::allows('update', $this->model());
    }

    /**
     * The history, newest first, each step with where it stands today: valid now, planned or earlier.
     *
     * @return Collection<int, array{id: int, from: string, price: string, standing: string, first: bool}>
     */
    #[Computed]
    public function steps(): Collection
    {
        $subscription = $this->model();
        $today = $this->today();
        $current = $subscription->priceHistory()->pointOn($today)->id;
        $first = $subscription->prices->first()?->id;
        $formats = Formats::current();

        return $subscription->prices->map(fn (SubscriptionPrice $step) => [
            'id' => $step->id,
            'from' => $formats->date($step->effective_from),
            'price' => $step->price()->format($formats),
            'standing' => $step->id === $current ? 'now' : ($step->effective_from->format('Y-m-d') > $today->format('Y-m-d') ? 'planned' : 'earlier'),
            'first' => $step->id === $first,
        ])->reverse()->values();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->household->timezone);
    }

    private function model(): Subscription
    {
        return $this->household->subscriptions()->readableBy(Auth::user(), $this->household)->with('prices')->findOrFail($this->subscriptionId);
    }
}; ?>

<section class="mt-10" aria-labelledby="price-heading" data-test="subscription-prices">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <h2 id="price-heading" class="text-lg font-semibold text-ink">{{ __('Price') }}</h2>

        @if ($this->canChange)
            <flux:modal.trigger name="price-changed">
                <flux:button icon="arrow-trending-up" data-test="price-changed-button">{{ __('Price changed') }}</flux:button>
            </flux:modal.trigger>
        @endif
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-300 bg-surface">
        <table class="w-full text-start" data-test="price-history">
            <caption class="sr-only">{{ __('Every price this Subscription has had, newest first') }}</caption>

            <thead class="border-b border-zinc-300 text-sm text-muted">
                <tr>
                    <th scope="col" class="p-4 text-start font-normal">{{ __('From') }}</th>
                    <th scope="col" class="p-4 text-start font-normal">{{ __('Price') }}</th>
                    <th scope="col" class="p-4 text-start font-normal"><span class="sr-only">{{ __('Status') }}</span></th>
                </tr>
            </thead>

            <tbody class="divide-y divide-zinc-300">
                @foreach ($this->steps as $step)
                    <tr wire:key="price-step-{{ $step['id'] }}" data-test="price-step">
                        <th scope="row" class="p-4 text-start font-medium tabular-nums">
                            {{ $step['from'] }}
                            @if ($step['first'])
                                <span class="block text-sm font-normal text-muted">{{ __('First price') }}</span>
                            @endif
                        </th>
                        <td class="p-4 font-medium whitespace-nowrap tabular-nums">{{ $step['price'] }}</td>
                        <td class="p-4 text-sm text-muted">
                            @if ($step['standing'] === 'now')
                                <span class="inline-flex items-center gap-1 font-medium text-success"><flux:icon name="check-circle" variant="mini" class="shrink-0" />{{ __('Valid now') }}</span>
                            @elseif ($step['standing'] === 'planned')
                                {{ __('Planned') }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($this->canChange)
        <flux:modal name="price-changed" aria-labelledby="price-changed-heading" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
            <form wire:submit="record" class="space-y-6" data-test="price-changed-form">
                <x-error-summary prefix="price-change-" />

                <div>
                    <flux:heading id="price-changed-heading" level="2" size="lg">{{ __('Price changed') }}</flux:heading>
                    <flux:subheading>{{ __('Payments from that day on use the new price. Earlier payments keep the old one.') }}</flux:subheading>
                </div>

                <flux:input id="price-change-price" error:id="price-change-error-price" wire:model="price" inputmode="decimal" :label="__('New price')" :description="__('What one payment costs from now on.')" required autocomplete="off" data-test="price-change-price" />

                <flux:input id="price-change-startsOn" error:id="price-change-error-startsOn" wire:model="startsOn" type="date" :label="__('Starts on')" :description="__('It can be a day in the future.')" required data-test="price-change-starts-on" />

                {{-- Only needed when the vendor moves to another currency, so it stays out of the way. --}}
                <div x-data="{ other: @js($changeCurrency) }" class="space-y-4">
                    <flux:button type="button" variant="subtle" size="sm" icon="chevron-down" x-on:click="other = ! other; $wire.set('changeCurrency', other, false)" x-bind:aria-expanded="other.toString()" aria-controls="price-change-currency-panel" data-test="price-change-other-currency">
                        {{ __('The currency changes too') }}
                    </flux:button>

                    <div id="price-change-currency-panel" x-show="other" x-cloak>
                        <flux:select id="price-change-currency" error:id="price-change-error-currency" wire:model="currency" :label="__('Currency')" data-test="price-change-currency">
                            @foreach (Currencies::getNames(app()->getLocale()) as $code => $currencyName)
                                <flux:select.option :value="$code">{{ $code }} – {{ $currencyName }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" data-test="price-change-save">{{ __('Save price') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</section>
