<?php

use App\Actions\Subscriptions\DeleteSubscription;
use App\Data\SubscriptionRow;
use App\Models\Household;
use App\Models\Subscription;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One Subscription, read in full. Whoever may change it also gets Edit and Delete.
 */
new class extends Component
{
    #[Locked]
    public Household $household;

    #[Locked]
    public int $subscriptionId;

    public function mount(Household $current_household, int $subscription): void
    {
        $this->household = $current_household;
        $this->subscriptionId = $current_household->subscriptions()->findOrFail($subscription)->id;

        Gate::authorize('view', $this->model());
    }

    public function confirmDelete(): void
    {
        Gate::authorize('delete', $this->model());

        Flux::modal('delete-subscription')->show();
    }

    public function delete(DeleteSubscription $deleteSubscription): void
    {
        $subscription = $this->model();

        Gate::authorize('delete', $subscription);

        $name = $this->row->name;

        $deleteSubscription->handle($subscription);

        session()->flash('confirmation', __(':name was deleted.', ['name' => $name]));

        $this->redirectRoute('subscriptions.index', ['current_household' => $this->household->ulid], navigate: true);
    }

    #[Computed]
    public function row(): SubscriptionRow
    {
        return SubscriptionRow::of($this->model(), $this->household);
    }

    #[Computed]
    public function canChange(): bool
    {
        return Gate::allows('update', $this->model());
    }

    public function render()
    {
        return $this->view()->title($this->row->name);
    }

    private function model(): Subscription
    {
        return $this->household->subscriptions()->with(['holder', 'category', 'paymentMethod', 'prices'])->findOrFail($this->subscriptionId);
    }
}; ?>

<section class="w-full max-w-2xl">
    @php($row = $this->row)

    <x-page-header :title="$row->name" :description="$row->price.' '.$row->cycle">
        @if ($this->canChange)
            <x-slot:actions>
                <flux:button icon="pencil" :href="route('subscriptions.edit', [$household, $row->id])" wire:navigate data-test="subscription-edit-button">{{ __('Edit') }}</flux:button>

                <flux:button icon="trash" variant="danger" wire:click="confirmDelete" data-test="subscription-delete-button">{{ __('Delete') }}</flux:button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <dl class="divide-y divide-zinc-300 rounded-xl border border-zinc-300 bg-surface" data-test="subscription-details">
        @php($lines = [
            __('Status') => $row->status->label(),
            $row->nextDateLabel => $row->nextDate,
            __('Holder') => $row->holder,
            __('Category') => $row->category,
            __('Payment method') => $row->paymentMethod ?? __('None'),
            __('Renews automatically') => $row->renewsAutomatically ? __('Yes') : __('No, you renew it by hand'),
        ])

        @foreach ($lines as $term => $detail)
            <div class="grid gap-1 p-4 sm:grid-cols-3">
                <dt class="text-sm text-muted">{{ $term }}</dt>
                <dd class="font-medium sm:col-span-2">{{ $detail }}</dd>
            </div>
        @endforeach

        @if (filled($row->url))
            <div class="grid gap-1 p-4 sm:grid-cols-3">
                <dt class="text-sm text-muted">{{ __('Web address') }}</dt>
                <dd class="font-medium break-all sm:col-span-2"><a href="{{ $row->url }}" target="_blank" rel="noopener noreferrer nofollow" class="text-accent underline">{{ $row->url }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></a></dd>
            </div>
        @endif

        @if (filled($row->notes))
            <div class="grid gap-1 p-4 sm:grid-cols-3">
                <dt class="text-sm text-muted">{{ __('Notes') }}</dt>
                <dd class="font-medium whitespace-pre-line break-words sm:col-span-2">{{ $row->notes }}</dd>
            </div>
        @endif
    </dl>

    <livewire:subscription-prices :household="$household" :subscription="$row->id" />

    <p class="mt-10">
        <a href="{{ route('subscriptions.index', $household) }}" wire:navigate class="text-accent underline">{{ __('Back to all Subscriptions') }}</a>
    </p>

    @if ($this->canChange)
        <flux:modal name="delete-subscription" aria-labelledby="delete-subscription-heading" focusable class="max-w-lg">
            <form wire:submit="delete" class="space-y-6">
                <div>
                    <flux:heading id="delete-subscription-heading" level="2" size="lg">{{ __('Delete :name?', ['name' => $row->name]) }}</flux:heading>

                    <flux:subheading>{{ __('It is deleted for good, and the statistics of past months change with it, because what was paid for it no longer counts. This cannot be undone.') }}</flux:subheading>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Keep it') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" type="submit" data-test="confirm-delete-subscription-button">{{ __('Delete for good') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</section>
