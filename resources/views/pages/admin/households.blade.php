<?php

use App\Data\HouseholdFacts;
use App\Support\ByteSize;
use App\Support\PlatformHealth;
use App\ValueObjects\Formats;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Households')] class extends Component {
    use WithPagination;

    /**
     * Each Household's name, creation date, user count and a coarse storage size: nothing of what is inside them (ADR 0003).
     *
     * @return LengthAwarePaginator<int, HouseholdFacts>
     */
    #[Computed]
    public function households(): LengthAwarePaginator
    {
        return app(PlatformHealth::class)->households(25);
    }

    #[Computed]
    public function formats(): Formats
    {
        return Formats::current();
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('Households')" :description="__('Every Household on this instance')" />

    <x-admin-nav />

    <x-admin-checklist />

    <table class="w-full text-start" data-test="households-table">
        <caption class="sr-only">{{ __('Households, newest first') }}</caption>
        <thead>
            <tr class="border-b border-zinc-300 text-start">
                <th scope="col" class="py-2 pe-4 text-start font-medium">{{ __('Name') }}</th>
                <th scope="col" class="py-2 pe-4 text-start font-medium">{{ __('Created') }}</th>
                <th scope="col" class="py-2 pe-4 text-end font-medium">{{ __('Users') }}</th>
                <th scope="col" class="py-2 text-end font-medium">{{ __('Storage') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($this->households as $household)
                <tr class="border-b border-zinc-200" wire:key="household-{{ $household->id }}" data-test="household-row">
                    <th scope="row" class="py-3 pe-4 text-start font-medium">{{ $household->name }}</th>
                    <td class="py-3 pe-4"><time datetime="{{ $household->createdAt->toIso8601String() }}">{{ $this->formats->date($household->createdAt) }}</time></td>
                    <td class="py-3 pe-4 text-end">{{ $this->formats->number($household->users) }}</td>
                    <td class="py-3 text-end">{{ ByteSize::label($household->storageBytes, $this->formats) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="py-8 text-center text-muted">{{ __('There are no Households yet.') }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <p class="mt-4 max-w-2xl text-sm text-muted">{{ __('Storage is an estimate of what a Household adds to the database, rounded. It does not say what is in it.') }}</p>

    <div class="mt-6">
        {{ $this->households->links() }}
    </div>
</section>
