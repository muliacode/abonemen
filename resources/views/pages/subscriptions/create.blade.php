<?php

use App\Models\Household;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Add Subscription')] class extends Component
{
    #[Locked]
    public Household $household;

    public function mount(Household $current_household): void
    {
        $this->household = $current_household;
    }
}; ?>

<section class="w-full max-w-2xl">
    <x-page-header :title="__('Add Subscription')" :description="__('Only the first four things are needed. The rest can wait.')" />

    <livewire:subscription-form :household="$household" />
</section>
