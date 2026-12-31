<?php

use App\Models\Household;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Categories, Tags and payment methods')] class extends Component
{
    #[Locked]
    public Household $household;

    public function mount(Household $household): void
    {
        Gate::authorize('view', $household);

        $this->household = $household;
    }
}; ?>

<section class="w-full">
    <x-pages::households.layout :household="$household" :heading="__('Categories, Tags and payment methods')" :subheading="__('How Subscriptions are grouped and paid for')">
        <div class="space-y-10">
            <livewire:household-list :household="$household" kind="category" />

            <livewire:household-list :household="$household" kind="payment-method" />

            <livewire:household-list :household="$household" kind="tag" />
        </div>
    </x-pages::households.layout>
</section>
