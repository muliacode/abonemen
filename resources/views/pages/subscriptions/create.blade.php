<?php

use App\Models\Household;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Add Subscription')] class extends Component
{
    #[Locked]
    public Household $household;

    /**
     * The id of an Ended Subscription to start a new one from ("Copy as new").
     */
    #[Url]
    public ?int $copy = null;

    public function mount(Household $current_household): void
    {
        $this->household = $current_household;
    }
}; ?>

<section class="w-full max-w-2xl">
    <x-page-header :title="__('Add Subscription')" :description="__('Only the first four things are needed. The rest can wait.')" />

    <livewire:subscription-form :household="$household" :copy="$copy" />
</section>
