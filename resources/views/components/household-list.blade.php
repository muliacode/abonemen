<?php

use App\Actions\Households\DeleteCategory;
use App\Actions\Households\DeletePaymentMethod;
use App\Actions\Households\DeleteTag;
use App\Actions\Households\SaveCategory;
use App\Actions\Households\SaveListItem;
use App\Actions\Households\SavePaymentMethod;
use App\Actions\Households\SaveTag;
use App\Exceptions\ListItemException;
use App\Models\Category;
use App\Models\Household;
use App\Models\PaymentMethod;
use App\Models\Tag;
use App\Rules\ListItemRules;
use App\Support\DefaultCategories;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One of the Household's three simple lists: its Categories, its Payment methods or its Tags. Everyone in the Household sees it;
 * whoever may change it adds, renames and deletes in place.
 */
new class extends Component {
    #[Locked]
    public Household $household;

    /**
     * Which list this is: "category", "payment-method" or "tag".
     */
    #[Locked]
    public string $kind = 'category';

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $deletingId = null;

    public string $newName = '';

    public string $editName = '';

    /**
     * The confirmation shown above the list until the User does something else.
     */
    public ?string $status = null;

    public function mount(Household $household, string $kind): void
    {
        abort_unless(in_array($kind, ['category', 'payment-method', 'tag'], true), 404);

        Gate::authorize('view', $household);

        $this->household = $household;
        $this->kind = $kind;
    }

    public function add(): void
    {
        $this->authorizeChange();

        $validated = $this->validate(['newName' => $this->nameRules()]);

        try {
            $this->saver()->create($this->household, $validated['newName']);
        } catch (ListItemException $exception) {
            $this->addError('newName', $exception->userMessage());

            return;
        }

        $this->reset('newName');
        $this->afterChange(__('Added.'));
    }

    public function edit(int $id): void
    {
        $this->authorizeChange();

        $item = $this->find($id);

        $this->editingId = $item->id;
        $this->editName = $item->name;
        $this->status = null;
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $id = $this->editingId;

        $this->editingId = null;
        $this->resetValidation();

        // The field being edited goes away, so focus goes back to the button that opened it.
        $this->js("setTimeout(() => document.querySelector('[data-edit-id=\"{$this->kind}-{$id}\"]')?.focus(), 50)");
    }

    public function saveEdit(): void
    {
        $this->authorizeChange();

        $item = $this->find((int) $this->editingId);

        $validated = $this->validate(['editName' => $this->nameRules()]);

        try {
            $this->saver()->rename($item, $validated['editName']);
        } catch (ListItemException $exception) {
            $this->addError('editName', $exception->userMessage());

            return;
        }

        $this->editingId = null;
        $this->afterChange(__('Saved.'));
    }

    public function confirmDelete(int $id): void
    {
        $this->authorizeChange();

        $this->deletingId = $this->find($id)->id;
        $this->status = null;
        $this->resetValidation();

        Flux::modal('delete-'.$this->kind)->show();
    }

    public function delete(DeleteCategory $deleteCategory, DeletePaymentMethod $deletePaymentMethod, DeleteTag $deleteTag): void
    {
        $this->authorizeChange();

        $item = $this->find((int) $this->deletingId);
        $name = $item->name;

        try {
            match (true) {
                $item instanceof Category => $deleteCategory->handle($item),
                $item instanceof Tag => $deleteTag->handle($item),
                default => $deletePaymentMethod->handle($item),
            };
        } catch (ListItemException $exception) {
            $this->addError('delete', $exception->userMessage());

            return;
        }

        Flux::modal('delete-'.$this->kind)->close();
        $this->deletingId = null;

        $this->afterChange(__(':name was deleted.', ['name' => $name]));
    }

    public function updated(): void
    {
        $this->status = null;
    }

    #[Computed]
    public function canChange(): bool
    {
        return Gate::allows($this->ability(), $this->household);
    }

    /**
     * The items, by name. The Category Subscriptions fall back to comes last.
     *
     * @return Collection<int, Category|PaymentMethod|Tag>
     */
    #[Computed]
    public function items(): Collection
    {
        return $this->query()->get()
            ->sortBy(fn (Category|PaymentMethod|Tag $item) => [$item instanceof Category && $item->is_fallback ? 1 : 0, mb_strtolower($item->name)])
            ->values();
    }

    /**
     * The name of the Category Subscriptions fall back to, read only while a delete is being confirmed.
     */
    #[Computed]
    public function fallbackName(): string
    {
        return $this->deletingId === null
            ? ''
            : (Category::where('household_id', $this->household->id)->where('is_fallback', true)->first()?->name ?? DefaultCategories::fallback(app()->getLocale()));
    }

    #[Computed]
    public function deleting(): Category|PaymentMethod|Tag|null
    {
        return $this->deletingId === null ? null : $this->items->firstWhere('id', $this->deletingId);
    }

    /**
     * The words of this list, so that its three uses read plainly.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function copy(): array
    {
        return match ($this->kind) {
            'category' => [
                'heading' => __('Categories'),
                'intro' => __('Every Subscription belongs to one Category, such as Streaming.'),
                'addLabel' => __('New Category'),
                'addHelp' => __('For example "Streaming".'),
                'addButton' => __('Add Category'),
                'empty' => __('There are no Categories yet.'),
            ],
            'tag' => [
                'heading' => __('Tags'),
                'intro' => __('Free labels you can put on any Subscription, across Categories. You can also make them while adding or changing a Subscription.'),
                'addLabel' => __('New Tag'),
                'addHelp' => __('For example "Family".'),
                'addButton' => __('Add Tag'),
                'empty' => __('There are no Tags yet.'),
            ],
            default => [
                'heading' => __('Payment methods'),
                'intro' => __('How Subscriptions are paid, so you can tell them apart.'),
                'addLabel' => __('New Payment method'),
                'addHelp' => __('A name you will recognise, such as "Visa ending 42". Never type a real card or bank number.'),
                'addButton' => __('Add Payment method'),
                'empty' => __('There are no Payment methods yet.'),
            ],
        };
    }

    private function ability(): string
    {
        return match ($this->kind) {
            'category' => 'manageCategories',
            'tag' => 'manageTags',
            default => 'managePaymentMethods',
        };
    }

    private function authorizeChange(): void
    {
        Gate::authorize($this->ability(), $this->household);
    }

    /**
     * @return array<int, mixed>
     */
    private function nameRules(): array
    {
        return match ($this->kind) {
            'category' => ListItemRules::categoryName(),
            'tag' => ListItemRules::tagName(),
            default => ListItemRules::paymentMethodLabel(),
        };
    }

    private function saver(): SaveListItem
    {
        return match ($this->kind) {
            'category' => app(SaveCategory::class),
            'tag' => app(SaveTag::class),
            default => app(SavePaymentMethod::class),
        };
    }

    private function query(): Builder
    {
        return match ($this->kind) {
            'category' => Category::where('household_id', $this->household->id),
            'tag' => Tag::where('household_id', $this->household->id),
            default => PaymentMethod::where('household_id', $this->household->id),
        };
    }

    /**
     * Find an item of this Household. One from anywhere else is not found, whatever id is sent.
     */
    private function find(int $id): Category|PaymentMethod|Tag
    {
        return $this->query()->findOrFail($id);
    }

    private function afterChange(string $message): void
    {
        unset($this->items, $this->deleting, $this->fallbackName);

        $this->status = $message;
    }
}; ?>

@php($copy = $this->copy)

<section aria-labelledby="{{ $kind }}-heading" class="space-y-4" data-test="{{ $kind }}-list">
    <div>
        <h3 id="{{ $kind }}-heading" class="text-base font-semibold">{{ $copy['heading'] }}</h3>
        <p class="text-sm text-muted">{{ $copy['intro'] }}</p>
    </div>

    @if ($this->canChange)
        <form wire:submit="add" class="space-y-4" data-test="{{ $kind }}-add-form">
            <x-error-summary :prefix="$kind.'-'" :only="['newName']" />

            <flux:input id="{{ $kind }}-newName" error:id="{{ $kind }}-error-newName" wire:model="newName" :label="$copy['addLabel']" :description="$copy['addHelp']" required data-test="{{ $kind }}-new-name" />

            <flux:button variant="primary" type="submit" data-test="{{ $kind }}-add-submit">{{ $copy['addButton'] }}</flux:button>
        </form>
    @endif

    {{-- Shown only when there is something to say, then focused so that it is read out. --}}
    @if (filled($status))
        <x-status-message :message="$status" wire:key="{{ $kind }}-status-{{ md5($status) }}" x-data x-init="$nextTick(() => $el.focus())" />
    @endif

    @if ($this->items->isEmpty())
        <p class="text-sm text-muted" data-test="{{ $kind }}-empty">{{ $copy['empty'] }}</p>
    @else
        <ul class="divide-y divide-zinc-300 rounded-lg border border-zinc-300 bg-surface" aria-labelledby="{{ $kind }}-heading">
            @foreach ($this->items as $item)
                <li wire:key="{{ $kind }}-{{ $item->id }}" class="px-3 py-1.5" data-test="{{ $kind }}-row">
                    @if ($this->canChange && $editingId === $item->id)
                        <form wire:submit="saveEdit" class="space-y-3" data-test="{{ $kind }}-edit-form">
                            <x-error-summary :prefix="$kind.'-edit-'" :only="['editName']" />

                            <flux:input id="{{ $kind }}-edit-editName" error:id="{{ $kind }}-edit-error-editName" wire:model="editName" :label="__('Name')" required x-init="$nextTick(() => $el.querySelector('input')?.focus())" data-test="{{ $kind }}-edit-name" />

                            <div class="flex gap-2">
                                <flux:button variant="primary" size="sm" type="submit" data-test="{{ $kind }}-edit-submit">{{ __('Save') }}</flux:button>
                                <flux:button variant="filled" size="sm" type="button" wire:click="cancelEdit" data-test="{{ $kind }}-edit-cancel">{{ __('Cancel') }}</flux:button>
                            </div>
                        </form>
                    @else
                        <div class="flex items-center justify-between gap-4">
                            <span class="min-w-0 break-words" data-test="{{ $kind }}-name">{{ $item->name }}</span>

                            @if ($this->canChange)
                                <div class="flex shrink-0 gap-2">
                                    <flux:button size="sm" icon="pencil" wire:click="edit({{ $item->id }})" :aria-label="__('Rename :name', ['name' => $item->name])" data-edit-id="{{ $kind }}-{{ $item->id }}" data-test="{{ $kind }}-edit-button" />

                                    @unless ($item instanceof Category && $item->is_fallback)
                                        <flux:button size="sm" icon="trash" wire:click="confirmDelete({{ $item->id }})" :aria-label="__('Delete :name', ['name' => $item->name])" data-test="{{ $kind }}-delete-button" />
                                    @endunless
                                </div>
                            @endif
                        </div>

                        @if ($item instanceof Category && $item->is_fallback)
                            <p class="mt-1 text-sm text-muted" data-test="fallback-note">{{ __('Subscriptions without a Category are kept here. You can rename it, but not delete it.') }}</p>
                        @endif
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($this->canChange)
        <flux:modal name="delete-{{ $kind }}" aria-labelledby="delete-{{ $kind }}-heading" :show="$errors->has('delete')" focusable class="max-w-lg">
            <form wire:submit="delete" class="space-y-6">
                <x-error-summary :prefix="'delete-'.$kind.'-'" :only="['delete']" />

                <div>
                    <flux:heading id="delete-{{ $kind }}-heading" level="2" size="lg">{{ __('Delete :name', ['name' => $this->deleting?->name ?? '']) }}</flux:heading>

                    <flux:subheading>
                        @if ($kind === 'category')
                            {{ __('Its Subscriptions move to :fallback.', ['fallback' => $this->fallbackName]) }}
                        @elseif ($kind === 'tag')
                            {{ __('It is taken off every Subscription that has it. The Subscriptions stay.') }}
                        @else
                            {{ __('Subscriptions paid with it are left with no Payment method.') }}
                        @endif
                    </flux:subheading>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" type="submit" data-test="confirm-delete-{{ $kind }}-button">{{ __('Delete') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</section>
