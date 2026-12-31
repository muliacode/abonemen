<?php

use App\Models\Household;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Takes a Household's data out in two open formats. The buttons submit a plain GET form to the download, so the file is streamed
 * by a normal request (HouseholdExportController) and works without JavaScript.
 */
new #[Title('Export')] class extends Component
{
    #[Locked]
    public Household $household;

    public function mount(Household $household): void
    {
        Gate::authorize('export', $household);

        $this->household = $household;
    }

    /**
     * Whether the User may also choose the whole Household, which is the Owner's.
     */
    #[Computed]
    public function canExportWhole(): bool
    {
        return Gate::allows('exportWhole', $this->household);
    }
}; ?>

<section class="w-full">
    <x-pages::households.layout :household="$household" :heading="__('Export')" :subheading="__('Take your data with you, in formats any program can read.')">
        <form method="get" class="space-y-6" data-test="export-form">
            <p class="text-ink">{{ __('The export holds the Subscriptions, their price history, minimum terms and payments, Categories, Payment methods, Tags and Members of this Household that you can see.') }}</p>

            @if ($this->canExportWhole)
                <fieldset class="space-y-3">
                    <legend class="mb-1 font-medium text-ink">{{ __('What to include') }}</legend>

                    <label class="flex min-h-11 items-start gap-3">
                        <input type="radio" name="scope" value="visible" checked class="mt-1 size-4 accent-accent" data-test="export-scope-visible">
                        <span>
                            <span class="block text-ink">{{ __('What I can see') }}</span>
                            <span class="block text-sm text-muted">{{ __('Only what you can see.') }}</span>
                        </span>
                    </label>

                    <label class="flex min-h-11 items-start gap-3">
                        <input type="radio" name="scope" value="household" class="mt-1 size-4 accent-accent" data-test="export-scope-household">
                        <span>
                            <span class="block text-ink">{{ __('Whole Household') }}</span>
                            <span class="block text-sm text-muted">{{ __('Everything in the Household, including anything hidden from others.') }}</span>
                        </span>
                    </label>
                </fieldset>
            @endif

            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary" formaction="{{ route('households.export.download', [$household, 'csv']) }}" data-test="export-csv">{{ __('Download as spreadsheet (CSV)') }}</flux:button>
                <flux:button type="submit" formaction="{{ route('households.export.download', [$household, 'json']) }}" data-test="export-json">{{ __('Download everything (JSON)') }}</flux:button>
            </div>

            <p class="text-sm text-muted">{{ __('The spreadsheet download is a ZIP file with one CSV file for each list. The JSON file holds everything in one file, with a version number.') }}</p>
        </form>
    </x-pages::households.layout>
</section>
