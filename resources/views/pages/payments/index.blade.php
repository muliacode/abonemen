<?php

use App\Models\Household;
use App\Models\Subscription;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The Household's "To confirm" view: every Due Payment of the Subscriptions the person may read, the oldest first, each one
 * tap from Paid. The list itself is the payments-list component, shared with the Subscription page.
 */
new #[Title('To confirm')] class extends Component
{
    #[Locked]
    public Household $household;

    public function mount(Household $current_household): void
    {
        Gate::authorize('viewAny', [Subscription::class, $current_household]);

        $this->household = $current_household;
    }
}; ?>

<section class="w-full max-w-4xl">
    <x-page-header :title="__('To confirm')" :description="$household->isRecorded() ? __('Confirm what was charged. Each payment is one tap from paid.') : __('Payments you still have to confirm. No new ones are added while you track payments as Projected.')" />

    <x-visibility-note :household="$household" />

    <livewire:payments-list :household="$household" />
</section>
