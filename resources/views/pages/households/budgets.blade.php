<?php

use App\Actions\Households\DeleteBudget;
use App\Actions\Households\SaveBudget;
use App\Data\BudgetFigures;
use App\Enums\BudgetScope;
use App\Exceptions\BudgetException;
use App\Export\Amount;
use App\Models\Budget;
use App\Models\Household;
use App\Rules\BudgetRules;
use App\Support\ExchangeRates;
use App\Support\HouseholdBudgets;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The Household's Budgets: a monthly amount for the whole Household, a Category or a Member, each with how much of it is used.
 *
 * Who sees what is BudgetPolicy's (Owners and Editors see all; a Member's own User sees that Member's Budget) and what is used
 * is BudgetUse's; the page only loads and prints (ADR 0024). Whoever may manage the Budgets adds, changes and deletes them here.
 */
new #[Title('Budgets')] class extends Component
{
    #[Locked]
    public Household $household;

    /**
     * What a new Budget is for: "household", "category:<id>" or "member:<id>".
     */
    public string $target = '';

    public string $amount = '';

    #[Locked]
    public ?int $editingId = null;

    public string $editAmount = '';

    #[Locked]
    public ?int $deletingId = null;

    /**
     * The confirmation shown above the list until the User does something else.
     */
    public ?string $status = null;

    public function mount(Household $household): void
    {
        Gate::authorize('viewAny', [Budget::class, $household]);

        $this->household = $household;
        $this->target = $this->firstChoice();
    }

    public function add(): void
    {
        Gate::authorize('create', [Budget::class, $this->household]);

        $validated = $this->validate([
            'target' => ['required', 'string', 'regex:/^(household|category:\d+|member:\d+)$/'],
            'amount' => BudgetRules::amount($this->household->main_currency),
        ], attributes: ['target' => __('What the Budget is for'), 'amount' => __('Amount a month')]);

        [$scope, $targetId] = $this->readTarget($validated['target']);

        try {
            app(SaveBudget::class)->create(
                $this->household,
                $scope,
                $targetId,
                BudgetRules::money($validated['amount'], $this->household->main_currency),
            );
        } catch (BudgetException $exception) {
            $this->addError('target', $exception->userMessage());

            return;
        }

        $this->reset('amount');
        $this->afterChange(__('Budget added.'));
        $this->target = $this->firstChoice();
    }

    public function edit(int $id): void
    {
        $budget = $this->find($id);

        Gate::authorize('update', $budget);

        $this->editingId = $budget->id;
        $this->editAmount = $this->plainAmount($budget);
        $this->status = null;
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $id = $this->editingId;

        $this->editingId = null;
        $this->resetValidation();

        // The field being edited goes away, so focus goes back to the button that opened it.
        $this->js("setTimeout(() => document.querySelector('[data-edit-id=\"budget-{$id}\"]')?.focus(), 50)");
    }

    public function saveEdit(): void
    {
        $budget = $this->find((int) $this->editingId);

        Gate::authorize('update', $budget);

        $validated = $this->validate(
            ['editAmount' => BudgetRules::amount($this->household->main_currency)],
            attributes: ['editAmount' => __('Amount a month')],
        );

        app(SaveBudget::class)->change($budget, BudgetRules::money($validated['editAmount'], $this->household->main_currency));

        $this->editingId = null;
        $this->afterChange(__('Saved.'));
    }

    public function confirmDelete(int $id): void
    {
        $budget = $this->find($id);

        Gate::authorize('delete', $budget);

        $this->deletingId = $budget->id;
        $this->status = null;
        $this->resetValidation();

        Flux::modal('delete-budget')->show();
    }

    public function delete(): void
    {
        $budget = $this->find((int) $this->deletingId);

        Gate::authorize('delete', $budget);

        app(DeleteBudget::class)->handle($budget);

        Flux::modal('delete-budget')->close();
        $this->deletingId = null;

        $this->afterChange(__('Budget deleted.'));
        $this->target = $this->firstChoice();
    }

    public function updated(): void
    {
        $this->status = null;
    }

    #[Computed]
    public function today(): CarbonImmutable
    {
        return $this->household->today();
    }

    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('create', [Budget::class, $this->household]);
    }

    /**
     * The Budgets the person may see, each with how much of it is used.
     *
     * @return list<BudgetFigures>
     */
    #[Computed]
    public function figures(): array
    {
        return app(HouseholdBudgets::class)->for(Auth::user(), $this->household, $this->today);
    }

    #[Computed]
    public function ratesAreOn(): bool
    {
        return app(ExchangeRates::class)->areOn();
    }

    /**
     * The oldest day of the exchange rates used by any Budget, when something was converted.
     */
    #[Computed]
    public function rateDate(): ?CarbonImmutable
    {
        $dates = array_filter(array_map(fn (BudgetFigures $figures) => $figures->rateDate, $this->figures));

        return $dates === [] ? null : min($dates);
    }

    /**
     * What a new Budget can be for: the Household, each Category and each Member that has no Budget yet, by group. One
     * Budget for each is enough, so a choice that has one is not offered again.
     *
     * @return array<string, array<string, string>> Group label, then the value of each choice and its label
     */
    #[Computed]
    public function choices(): array
    {
        if (! $this->canManage) {
            return [];
        }

        $budgets = Budget::query()->where('household_id', $this->household->id)->get();

        $categories = $this->household->categories()->get()
            ->reject(fn ($category) => $budgets->contains(fn (Budget $budget) => $budget->scope === BudgetScope::Category && $budget->category_id === $category->id))
            ->sortBy(fn ($category) => mb_strtolower($category->name))
            ->mapWithKeys(fn ($category) => ['category:'.$category->id => $category->name])
            ->all();

        $members = $this->household->members()->get()
            ->reject(fn ($member) => $budgets->contains(fn (Budget $budget) => $budget->scope === BudgetScope::Member && $budget->member_id === $member->id))
            ->sortBy(fn ($member) => mb_strtolower($member->label()))
            ->mapWithKeys(fn ($member) => ['member:'.$member->id => $member->label()])
            ->all();

        // The whole Household stands alone, ahead of the two groups.
        return array_filter([
            '' => $budgets->contains(fn (Budget $budget) => $budget->scope === BudgetScope::Household) ? [] : ['household' => __('The whole Household')],
            __('Categories') => $categories,
            __('Members') => $members,
        ]);
    }

    #[Computed]
    public function deleting(): ?Budget
    {
        return $this->deletingId === null ? null : Budget::query()->where('household_id', $this->household->id)->with(['category', 'member'])->find($this->deletingId);
    }

    /**
     * The first thing a new Budget can be for, so that the choice always starts on something.
     */
    private function firstChoice(): string
    {
        foreach ($this->choices as $group) {
            foreach (array_keys($group) as $value) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Read the value of a choice into what it is for.
     *
     * @return array{0: BudgetScope, 1: int|null}
     */
    private function readTarget(string $target): array
    {
        if ($target === 'household') {
            return [BudgetScope::Household, null];
        }

        if (preg_match('/^(category|member):(\d+)$/', $target, $matches)) {
            return [BudgetScope::from($matches[1]), (int) $matches[2]];
        }

        throw BudgetException::unknownTarget();
    }

    /**
     * Find a Budget of this Household that the person may see. One from anywhere else is not found, whatever id is sent.
     */
    private function find(int $id): Budget
    {
        return Budget::query()->where('household_id', $this->household->id)->findOrFail($id);
    }

    private function plainAmount(Budget $budget): string
    {
        return Amount::decimal($budget->amount_minor, $this->household->main_currency);
    }

    private function afterChange(string $message): void
    {
        unset($this->figures, $this->choices, $this->deleting, $this->rateDate);

        $this->status = $message;
    }
}; ?>

<section class="w-full">
    <x-pages::households.layout :household="$household" :heading="__('Budgets')" :subheading="__('What the Household plans to spend each month')">
        @php
            $formats = Formats::current();
            $main = $household->main_currency;
        @endphp

        <div class="space-y-8">
            {{-- Shown only when there is something to say, then focused so that it is read out. --}}
            @if (filled($status))
                <x-status-message :message="$status" wire:key="budget-status-{{ md5($status) }}" x-data x-init="$nextTick(() => $el.focus())" />
            @endif

            <section aria-labelledby="budget-list-heading" class="space-y-4" data-test="budget-list">
                <h3 id="budget-list-heading" class="text-base font-semibold">{{ __('Your Budgets') }}</h3>

                @if (! $this->ratesAreOn)
                    <p class="max-w-prose text-sm text-muted" data-test="budget-rates-off">{{ __('Only subscriptions in :currency are counted. Turn on exchange rates to include others.', ['currency' => $main]) }}</p>
                @elseif ($this->rateDate)
                    <p class="max-w-prose text-sm text-muted" data-test="budget-rate-date">{{ __('Other currencies are converted at ECB rates of :date.', ['date' => $formats->date($this->rateDate, withYear: $this->rateDate->year !== $this->today->year)]) }}</p>
                @endif

                @if ($this->figures === [])
                    <p class="text-sm text-muted" data-test="budget-empty">{{ $this->canManage ? __('There are no Budgets yet. Add one above to see how much of it is used.') : __('There are no Budgets to show.') }}</p>
                @else
                    <ul class="space-y-4">
                        @foreach ($this->figures as $figures)
                            @php
                                $budget = $figures->budget;
                                $over = $figures->isOver();
                                $summary = __(':use of :amount, :percent%', ['use' => $figures->use->format($formats), 'amount' => $figures->amount->format($formats), 'percent' => $figures->percent]);
                                $sentence = __(':subject: up to :amount a month', ['subject' => $budget->subject(), 'amount' => $figures->amount->format($formats)]);
                            @endphp

                            <li wire:key="budget-{{ $budget->id }}" class="rounded-xl border border-zinc-300 bg-surface p-4" data-test="budget-row" data-scope="{{ $budget->scope->value }}" data-over="{{ $over ? 'yes' : 'no' }}">
                                @if ($this->canManage && $editingId === $budget->id)
                                    <form wire:submit="saveEdit" class="space-y-3" data-test="budget-edit-form">
                                        <x-error-summary prefix="budget-edit-" :only="['editAmount']" />

                                        <flux:input id="budget-edit-editAmount" error:id="budget-edit-error-editAmount" wire:model="editAmount" inputmode="decimal" :label="__('Amount a month for :subject, in :currency', ['subject' => $budget->subject(), 'currency' => $main])" required x-init="$nextTick(() => $el.querySelector('input')?.focus())" data-test="budget-edit-amount" />

                                        <div class="flex gap-2">
                                            <flux:button variant="primary" size="sm" type="submit" data-test="budget-edit-submit">{{ __('Save') }}</flux:button>
                                            <flux:button variant="filled" size="sm" type="button" wire:click="cancelEdit" data-test="budget-edit-cancel">{{ __('Cancel') }}</flux:button>
                                        </div>
                                    </form>
                                @else
                                    <div class="flex items-start justify-between gap-4">
                                        <h4 class="min-w-0 break-words text-base font-semibold" data-test="budget-sentence">{{ $sentence }}</h4>

                                        @if ($this->canManage)
                                            <div class="flex shrink-0 gap-2">
                                                <flux:button size="sm" icon="pencil" wire:click="edit({{ $budget->id }})" :aria-label="__('Change the amount of :subject', ['subject' => $budget->subject()])" data-edit-id="budget-{{ $budget->id }}" data-test="budget-edit-button" />
                                                <flux:button size="sm" icon="trash" wire:click="confirmDelete({{ $budget->id }})" :aria-label="__('Delete the Budget of :subject', ['subject' => $budget->subject()])" data-test="budget-delete-button" />
                                            </div>
                                        @endif
                                    </div>

                                    {{-- The bar says it in words as well: the figures, and whether it is over. Colour is only a second cue. --}}
                                    <div class="mt-3 h-3 w-full overflow-hidden rounded-full border border-control-border bg-paper" role="progressbar" aria-label="{{ $sentence }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ min($figures->percent, 100) }}" aria-valuetext="{{ $summary }}" data-test="budget-bar">
                                        <div class="h-full {{ $over ? 'bg-danger' : 'bg-accent' }}" style="width: {{ min($figures->percent, 100) }}%"></div>
                                    </div>

                                    <p class="mt-2 font-medium tabular-nums" data-test="budget-use">{{ $summary }}</p>

                                    @if ($over)
                                        <p class="mt-1 flex items-center gap-2 font-medium text-danger" data-test="budget-over">
                                            <flux:icon name="exclamation-triangle" variant="mini" class="shrink-0" />
                                            {{ __('Over budget by :amount', ['amount' => $figures->overBy()->format($formats)]) }}
                                        </p>
                                    @else
                                        <p class="mt-1 flex items-center gap-2 text-success" data-test="budget-fine">
                                            <flux:icon name="check-circle" variant="mini" class="shrink-0" />
                                            {{ $figures->left() ? __(':amount left', ['amount' => $figures->left()->format($formats)]) : __('Used up exactly') }}
                                        </p>
                                    @endif

                                    @if ($figures->uncounted !== [] && $this->ratesAreOn)
                                        <p class="mt-1 text-sm text-muted" data-test="budget-uncounted">{{ __('Not counted: there is no exchange rate for :currencies.', ['currencies' => implode(', ', $figures->uncounted)]) }}</p>
                                    @endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            @if ($this->canManage)
                <section aria-labelledby="budget-add-heading" data-test="budget-add">
                    <h3 id="budget-add-heading" class="text-base font-semibold">{{ __('Add a Budget') }}</h3>

                    @if ($this->choices === [])
                        <p class="mt-1 text-sm text-muted" data-test="budget-all-set">{{ __('Everything already has a Budget.') }}</p>
                    @else
                        <form wire:submit="add" class="mt-3 space-y-4" data-test="budget-add-form">
                            <x-error-summary prefix="budget-" :only="['target', 'amount']" />

                            <flux:select id="budget-target" error:id="budget-error-target" wire:model="target" :label="__('What is it for?')" required data-test="budget-target">
                                @foreach ($this->choices as $group => $options)
                                    @if ($group === '')
                                        @foreach ($options as $value => $label)
                                            <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                                        @endforeach
                                    @else
                                        <optgroup label="{{ $group }}">
                                            @foreach ($options as $value => $label)
                                                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                @endforeach
                            </flux:select>

                            <flux:input id="budget-amount" error:id="budget-error-amount" wire:model="amount" inputmode="decimal" :label="__('Amount a month, in :currency', ['currency' => $main])" :description="__('For example 100 or 99.50.')" required data-test="budget-amount" />

                            <flux:button variant="primary" type="submit" data-test="budget-add-submit">{{ __('Add Budget') }}</flux:button>
                        </form>
                    @endif
                </section>
            @endif
        </div>

        @if ($this->canManage)
            <flux:modal name="delete-budget" aria-labelledby="delete-budget-heading" focusable class="max-w-lg">
                <form wire:submit="delete" class="space-y-6">
                    <div>
                        <flux:heading id="delete-budget-heading" level="2" size="lg">{{ __('Delete the Budget of :subject', ['subject' => $this->deleting ? $this->deleting->subject() : '']) }}</flux:heading>

                        <flux:subheading>{{ __('Only the Budget goes. The Subscriptions stay.') }}</flux:subheading>
                    </div>

                    <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                        <flux:modal.close>
                            <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button variant="danger" type="submit" data-test="confirm-delete-budget-button">{{ __('Delete') }}</flux:button>
                    </div>
                </form>
            </flux:modal>
        @endif
    </x-pages::households.layout>
</section>
