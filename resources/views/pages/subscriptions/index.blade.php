<?php

use App\Data\SubscriptionRow;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Subscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Everything the Household pays for, with a search, a sort and filters.
 *
 * The name, notes and web address are stored protected, so they cannot be searched or sorted in the database: this
 * loads the Household's Subscriptions that the person may read and searches, sorts and groups them in memory
 * (ADR 0010). The plain columns (status, Category, Holder, Payment method) are filtered in the query first.
 */
new #[Title('Subscriptions')] class extends Component
{
    #[Locked]
    public Household $household;

    // Deliberately not in the URL: what is typed here can be a protected name or note, and addresses end up in logs,
    // referrers and browser history.
    public string $search = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $holder = '';

    #[Url(as: 'paid-with')]
    public string $paymentMethod = '';

    #[Url]
    public string $tag = '';

    #[Url]
    public string $sort = 'next';

    public function mount(Household $current_household): void
    {
        Gate::authorize('viewAny', [Subscription::class, $current_household]);

        $this->household = $current_household;
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'category', 'holder', 'paymentMethod', 'tag');
    }

    #[Computed]
    public function canCreate(): bool
    {
        return Gate::allows('create', [Subscription::class, $this->household]);
    }

    /**
     * @return Collection<int, SubscriptionRow>
     */
    #[Computed]
    public function rows(): Collection
    {
        $needle = mb_strtolower(trim($this->search));

        $rows = Subscription::query()
            ->readableBy(Auth::user(), $this->household)
            ->where('household_id', $this->household->id)
            ->when(SubscriptionStatus::tryFrom($this->status), fn ($query, $status) => $query->where('status', $status))
            ->when(ctype_digit($this->category), fn ($query) => $query->where('category_id', (int) $this->category))
            ->when(ctype_digit($this->holder), fn ($query) => $query->where('holder_id', (int) $this->holder))
            ->when($this->paymentMethod === 'none', fn ($query) => $query->whereNull('payment_method_id'))
            ->when(ctype_digit($this->paymentMethod), fn ($query) => $query->where('payment_method_id', (int) $this->paymentMethod))
            ->when(ctype_digit($this->tag), fn ($query) => $query->whereHas('tags', fn ($tags) => $tags->whereKey((int) $this->tag)))
            ->with(['holder', 'category', 'paymentMethod', 'prices', 'tags'])
            ->withMax('logo as logo_updated_at', 'updated_at')
            ->get()
            ->map(fn (Subscription $subscription) => SubscriptionRow::of($subscription, $this->household))
            ->when($needle !== '', fn (Collection $rows) => $rows->filter(fn (SubscriptionRow $row) => $this->matches($row, $needle)));

        return $this->sorted($rows);
    }

    /**
     * How many Subscriptions the person can read at all, to tell "none yet" from "none that match".
     */
    #[Computed]
    public function total(): int
    {
        return Subscription::query()->readableBy(Auth::user(), $this->household)->where('household_id', $this->household->id)->count();
    }

    public function filtersAreOn(): bool
    {
        return filled($this->search) || filled($this->status) || filled($this->category) || filled($this->holder) || filled($this->paymentMethod) || filled($this->tag);
    }

    /**
     * @return Collection<int, \App\Models\Category>
     */
    #[Computed]
    public function categories(): Collection
    {
        return $this->household->categories()->get()->sortBy(fn ($category) => mb_strtolower($category->name))->values();
    }

    /**
     * @return Collection<int, \App\Models\Member>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->household->members()->get()->sortBy(fn ($member) => mb_strtolower($member->label()))->values();
    }

    /**
     * @return Collection<int, \App\Models\PaymentMethod>
     */
    #[Computed]
    public function paymentMethods(): Collection
    {
        return $this->household->paymentMethods()->get()->sortBy(fn ($method) => mb_strtolower($method->name))->values();
    }

    /**
     * @return Collection<int, \App\Models\Tag>
     */
    #[Computed]
    public function tags(): Collection
    {
        return $this->household->tags()->get()->sortBy(fn ($tag) => mb_strtolower($tag->name))->values();
    }

    private function matches(SubscriptionRow $row, string $needle): bool
    {
        foreach ([$row->name, $row->notes, $row->url, $row->holder, $row->category, $row->paymentMethod, ...$row->tags] as $text) {
            if ($text !== null && str_contains(mb_strtolower($text), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, SubscriptionRow>  $rows
     * @return Collection<int, SubscriptionRow>
     */
    private function sorted(Collection $rows): Collection
    {
        $by = match ($this->sort) {
            'name' => fn (SubscriptionRow $row) => [mb_strtolower($row->name)],
            'holder' => fn (SubscriptionRow $row) => [mb_strtolower($row->holder), mb_strtolower($row->name)],
            'category' => fn (SubscriptionRow $row) => [mb_strtolower($row->category), mb_strtolower($row->name)],
            default => fn (SubscriptionRow $row) => [$row->dateSortKey, mb_strtolower($row->name)],
        };

        return $rows->sortBy($by)->values();
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('Subscriptions')" :description="__('Everything the Household pays for, and when.')">
        @if ($this->canCreate)
            <x-slot:actions>
                <flux:button variant="primary" icon="plus" :href="route('subscriptions.create', $household)" wire:navigate data-test="subscription-add-button">{{ __('Add Subscription') }}</flux:button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-visibility-note :household="$household" />

    @if ($this->total === 0)
        <div class="rounded-xl border border-zinc-300 bg-surface p-6" data-test="subscriptions-empty">
            <h2 class="text-lg font-semibold">{{ __('No Subscriptions yet') }}</h2>

            <p class="mt-1 max-w-prose text-muted">
                {{ $this->canCreate ? __('Add the first one: it takes a name, a price and the next payment date.') : (Gate::allows('viewEverything', [Subscription::class, $household]) ? __('Nothing has been added to this Household yet.') : __('There is nothing here that you can see yet.')) }}
            </p>

            @if ($this->canCreate)
                <flux:button class="mt-4" variant="primary" icon="plus" :href="route('subscriptions.create', $household)" wire:navigate>{{ __('Add Subscription') }}</flux:button>
            @endif
        </div>
    @else
        <div role="search" aria-label="{{ __('Find Subscriptions') }}" class="mb-6 space-y-4" data-test="subscription-filters">
            <flux:input id="search" wire:model.live.debounce.300ms="search" type="search" :label="__('Search')" :description="__('Looks in the name, notes, web address, Holder, Category, Payment method and Tags.')" autocomplete="off" data-test="subscription-search" />

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <flux:select id="status" wire:model.live="status" :label="__('Status')" data-test="subscription-filter-status">
                    <flux:select.option value="">{{ __('Any') }}</flux:select.option>
                    @foreach (\App\Enums\SubscriptionStatus::cases() as $case)
                        <flux:select.option :value="$case->value">{{ $case->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select id="category" wire:model.live="category" :label="__('Category')" data-test="subscription-filter-category">
                    <flux:select.option value="">{{ __('Any') }}</flux:select.option>
                    @foreach ($this->categories as $item)
                        <flux:select.option :value="$item->id">{{ $item->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select id="holder" wire:model.live="holder" :label="__('Holder')" data-test="subscription-filter-holder">
                    <flux:select.option value="">{{ __('Anyone') }}</flux:select.option>
                    @foreach ($this->members as $member)
                        <flux:select.option :value="$member->id">{{ $member->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select id="paymentMethod" wire:model.live="paymentMethod" :label="__('Payment method')" data-test="subscription-filter-payment-method">
                    <flux:select.option value="">{{ __('Any') }}</flux:select.option>
                    <flux:select.option value="none">{{ __('None') }}</flux:select.option>
                    @foreach ($this->paymentMethods as $method)
                        <flux:select.option :value="$method->id">{{ $method->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($this->tags->isNotEmpty())
                    <flux:select id="tag" wire:model.live="tag" :label="__('Tag')" data-test="subscription-filter-tag">
                        <flux:select.option value="">{{ __('Any') }}</flux:select.option>
                        @foreach ($this->tags as $item)
                            <flux:select.option :value="$item->id">{{ $item->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif

                <flux:select id="sort" wire:model.live="sort" :label="__('Sort by')" data-test="subscription-sort">
                    <flux:select.option value="next">{{ __('Next payment') }}</flux:select.option>
                    <flux:select.option value="name">{{ __('Name') }}</flux:select.option>
                    <flux:select.option value="holder">{{ __('Holder') }}</flux:select.option>
                    <flux:select.option value="category">{{ __('Category') }}</flux:select.option>
                </flux:select>
            </div>

            <div class="flex flex-wrap items-center gap-4">
                {{-- Said aloud when the list changes, so a person who cannot see it still hears how many are left. --}}
                <p role="status" class="text-sm text-muted" data-test="subscription-count">{{ trans_choice(':count Subscription|:count Subscriptions', $this->rows->count()) }}</p>

                @if ($this->filtersAreOn())
                    <flux:button size="sm" variant="filled" wire:click="clearFilters" data-test="subscription-clear-filters">{{ __('Clear search and filters') }}</flux:button>
                @endif
            </div>
        </div>

        @if ($this->rows->isEmpty())
            <p class="rounded-xl border border-zinc-300 bg-surface p-6 text-muted" data-test="subscriptions-none-match">{{ __('No Subscription matches. Try fewer filters.') }}</p>
        @else
            <ul class="divide-y divide-zinc-300 rounded-xl border border-zinc-300 bg-surface" aria-label="{{ __('Subscriptions') }}">
                @foreach ($this->rows as $row)
                    <li wire:key="subscription-{{ $row->id }}" class="grid gap-x-6 gap-y-1 p-4 sm:grid-cols-[minmax(0,1fr)_auto]" data-test="subscription-row">
                        <div class="flex min-w-0 items-start gap-3">
                            <x-subscription-logo :name="$row->name" :url="$row->logoUrl($household)" />

                            <div class="min-w-0">
                            <h2 class="text-base font-semibold">
                                <a href="{{ route('subscriptions.show', [$household, $row->id]) }}" wire:navigate class="break-words underline-offset-2 hover:underline" data-test="subscription-link">{{ $row->name }}</a>
                            </h2>

                            <p class="text-sm text-muted">
                                {{ __('Held by :holder', ['holder' => $row->holder]) }} · {{ $row->category }}@if ($row->paymentMethod) · {{ $row->paymentMethod }}@endif
                            </p>

                            @if ($row->tags !== [])
                                <p class="text-sm text-muted" data-test="subscription-tags">{{ __('Tags') }}: {{ implode(', ', $row->tags) }}</p>
                            @endif

                            @if ($row->status !== \App\Enums\SubscriptionStatus::Active)
                                <p class="text-sm font-medium" data-test="subscription-status">{{ $row->status->label() }}</p>
                            @endif
                            </div>
                        </div>

                        <div class="sm:text-end">
                            <p class="font-medium" data-test="subscription-price-line">{{ $row->price }} {{ $row->cycle }}</p>

                            @if ($row->showsNextDate)
                                <p class="text-sm text-muted" data-test="subscription-next-date">
                                    {{ $row->nextDateLabel }}: {{ $row->nextDate }}
                                </p>
                            @elseif (filled($row->statusNote))
                                <p class="text-sm text-muted" data-test="subscription-status-note">{{ $row->statusNote }}</p>
                            @endif

                            @if ($row->showsNextDate && $row->dateHasPassed && ! $row->renewsAutomatically)
                                <p class="text-sm font-medium text-warning" data-test="subscription-date-passed">
                                    <flux:icon name="exclamation-triangle" variant="mini" class="inline" />
                                    {{ __('The date has passed. Renew it by hand.') }}
                                </p>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</section>
