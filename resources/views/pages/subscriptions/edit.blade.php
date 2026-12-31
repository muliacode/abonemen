<?php

use App\Models\Household;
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
        $this->subscriptionId = $current_household->subscriptions()->findOrFail($subscription)->id;
    }
}; ?>

<section class="w-full max-w-2xl">
    <x-page-header :title="__('Edit Subscription')" :description="__('Change anything, including who holds it.')" />

    <livewire:subscription-form :household="$household" :subscription="$subscriptionId" />
</section>
