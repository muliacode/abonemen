<?php

use App\Models\Household;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit Subscription')] class extends Component
{
    #[Locked]
    public Household $household;

    #[Locked]
    public int $subscriptionId;

    public function mount(Household $current_household, int $subscription): void
    {
        $this->household = $current_household;
        $this->subscriptionId = $current_household->subscriptions()->readableBy(Auth::user(), $current_household)->findOrFail($subscription)->id;
    }
}; ?>

<section class="w-full max-w-2xl">
    {{-- Only someone who may hand a Subscription to another Member is told they can. --}}
    <x-page-header :title="__('Edit Subscription')" :description="Gate::allows('assignHolder', [\App\Models\Subscription::class, $household]) ? __('Change anything, including who holds it.') : __('Change anything except who holds it.')" />

    <livewire:subscription-form :household="$household" :subscription="$subscriptionId" />
</section>
