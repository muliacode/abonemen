<?php

use App\Data\NeedsActionItem;
use App\Models\Household;
use App\Models\Subscription;
use App\Support\NeedsAction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Needs your attention": the few things a Household should act on, each with one button to open the Subscription, and
 * nothing at all when there is nothing to do.
 *
 * It only reads. What belongs on the list is decided by NeedsAction, over the Subscriptions the person may read.
 */
new class extends Component
{
    #[Locked]
    public Household $household;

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
}; ?>

{{-- Always one root, as Livewire needs; it holds nothing when there is nothing to do. --}}
<div>
    @if ($this->items !== [])
        <section aria-labelledby="needs-action-heading" class="mb-10" data-test="needs-action">
            <h2 id="needs-action-heading" class="mb-4 text-xl font-semibold">{{ __('Needs your attention') }}</h2>

            <ul class="divide-y divide-zinc-300 rounded-xl border border-zinc-300 bg-surface" aria-labelledby="needs-action-heading">
                @foreach ($this->items as $item)
                    <li wire:key="needs-action-{{ $item->subscription->id }}" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 p-4" data-test="needs-action-item" data-kind="{{ $item->kind->value }}">
                        <div class="min-w-0 flex-1 basis-64">
                            <h3 class="break-words text-base font-semibold">{{ $item->subscription->name }}</h3>
                            <p class="max-w-prose text-muted" data-test="needs-action-reason">{{ $item->reason() }}</p>
                        </div>

                        <flux:button :href="route('subscriptions.show', [$household, $item->subscription->id])" wire:navigate data-test="needs-action-open">{{ __('Open Subscription') }}<span class="sr-only"> {{ $item->subscription->name }}</span></flux:button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
