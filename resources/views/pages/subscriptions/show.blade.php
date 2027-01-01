<?php

use App\Actions\Subscriptions\DeleteSubscription;
use App\Data\SubscriptionRow;
use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\LifecycleAction;
use App\Enums\Visibility;
use App\Exceptions\LifecycleException;
use App\Models\Household;
use App\Models\Subscription;
use App\Support\SubscriptionLifecycle;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One Subscription, read in full. Whoever may change it also gets Edit and Delete, and the lifecycle buttons that are
 * valid right now: what is valid is decided by SubscriptionLifecycle, never here.
 */
new class extends Component
{
    #[Locked]
    public Household $household;

    #[Locked]
    public int $subscriptionId;

    /**
     * The lifecycle action waiting in the dialog for its date or its confirmation, as its value.
     */
    #[Locked]
    public ?string $pending = null;

    /**
     * The date typed in the dialog, as Y-m-d.
     */
    public string $date = '';

    public ?string $status = null;

    public function mount(Household $current_household, int $subscription): void
    {
        $this->household = $current_household;
        // One the person may not read is not found, exactly as one that does not exist.
        $this->subscriptionId = $current_household->subscriptions()->readableBy(Auth::user(), $current_household)->findOrFail($subscription)->id;

        Gate::authorize('view', $this->model());
    }

    /**
     * A lifecycle button was pressed. Moves that need a date or are final open the dialog first; the others happen at once.
     */
    public function start(string $action, SubscriptionLifecycle $lifecycle): void
    {
        $subscription = $this->model();

        Gate::authorize('changeLifecycle', $subscription);

        $this->resetErrorBag();
        $this->status = null;

        $action = LifecycleAction::tryFrom($action) ?? abort(404);
        $suggested = $lifecycle->suggestedDate($subscription, $action);

        try {
            $lifecycle->check($subscription, $action, $suggested);
        } catch (LifecycleException $exception) {
            $this->refuse($exception);

            return;
        }

        // Cancelling always asks first, even when it needs no date: for a Trial cancelled in time it says it costs nothing.
        if (! $lifecycle->asksForDate($subscription, $action) && ! $action->isFinal() && $action !== LifecycleAction::Cancel) {
            $this->perform($action, null, $lifecycle);

            return;
        }

        $this->pending = $action->value;
        $this->date = $suggested?->format('Y-m-d') ?? '';

        Flux::modal('lifecycle')->show();
    }

    /**
     * The dialog was confirmed.
     */
    public function confirm(SubscriptionLifecycle $lifecycle): void
    {
        Gate::authorize('changeLifecycle', $this->model());

        $this->resetErrorBag();

        $action = LifecycleAction::tryFrom((string) $this->pending) ?? abort(404);
        $date = null;

        if ($lifecycle->asksForDate($this->model(), $action)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $this->date) ?: null;

            if ($date !== null && $date->format('Y-m-d') !== $this->date) {
                $date = null;
            }
        }

        $this->perform($action, $date, $lifecycle);
    }

    public function updated(): void
    {
        $this->status = null;
    }

    public function confirmDelete(): void
    {
        Gate::authorize('delete', $this->model());

        Flux::modal('delete-subscription')->show();
    }

    public function delete(DeleteSubscription $deleteSubscription): void
    {
        $subscription = $this->model();

        Gate::authorize('delete', $subscription);

        $name = $this->row->name;

        $deleteSubscription->handle($subscription);

        session()->flash('confirmation', __(':name was deleted.', ['name' => $name]));

        $this->redirectRoute('subscriptions.index', ['current_household' => $this->household->ulid], navigate: true);
    }

    #[Computed]
    public function row(): SubscriptionRow
    {
        return SubscriptionRow::of($this->model(), $this->household);
    }

    #[Computed]
    public function canChange(): bool
    {
        return Gate::allows('update', $this->model());
    }

    /**
     * The lifecycle buttons that are valid for the Subscription right now, none for someone who may only read.
     *
     * @return list<LifecycleAction>
     */
    #[Computed]
    public function actions(): array
    {
        $subscription = $this->model();

        return $this->canChangeLifecycle ? app(SubscriptionLifecycle::class)->available($subscription) : [];
    }

    /**
     * Who may see the Subscription, in a sentence. Only shown to whoever may change it: a Viewer shared with is not told who else is.
     */
    #[Computed]
    public function visibilitySummary(): string
    {
        $subscription = $this->model();

        $everyone = match ($subscription->visibility) {
            Visibility::Everyone => true,
            Visibility::HouseholdDefault => $this->household->default_visibility === HouseholdVisibility::Everyone,
            Visibility::Restricted => false,
        };

        if ($everyone) {
            return __('Everyone in the Household');
        }

        $grants = $subscription->visibilityGrants;
        $people = $this->household->members()->whereIn('user_id', $grants->pluck('user_id')->filter()->all())->get()
            ->map(fn ($member) => $member->label())->sortBy(fn (string $label) => mb_strtolower($label))->values()->all();
        $roles = $grants->pluck('role')->filter()->map(fn (string $role) => __('everyone who is a :role', ['role' => HouseholdRole::from($role)->label()]))->sort()->values()->all();
        $extra = [...$people, ...$roles];

        return $extra === []
            ? __('Owners, Editors and the Holder')
            : __('Owners, Editors and the Holder, plus :people', ['people' => implode(', ', $extra)]);
    }

    #[Computed]
    public function canDelete(): bool
    {
        return Gate::allows('delete', $this->model());
    }

    #[Computed]
    public function canChangeLifecycle(): bool
    {
        return Gate::allows('changeLifecycle', $this->model());
    }

    #[Computed]
    public function hasPayments(): bool
    {
        return $this->model()->payments()->exists();
    }

    #[Computed]
    public function canCopy(): bool
    {
        $subscription = $this->model();

        return $subscription->status === \App\Enums\SubscriptionStatus::Ended && Gate::allows('copy', $subscription);
    }

    /**
     * The action in the dialog.
     */
    #[Computed]
    public function pendingAction(): ?LifecycleAction
    {
        return LifecycleAction::tryFrom((string) $this->pending);
    }

    /**
     * Whether the action in the dialog asks for a date. Cancelling a Trial in time does not: it stops with its free period.
     */
    #[Computed]
    public function asksForDate(): bool
    {
        $action = $this->pendingAction;

        return $action !== null && app(SubscriptionLifecycle::class)->asksForDate($this->model(), $action);
    }

    /**
     * The day a Trial that is cancelled in time stops, for the dialog to say, or null when the action is anything else.
     */
    #[Computed]
    public function trialStopsOn(): ?string
    {
        $action = $this->pendingAction;
        $subscription = $this->model();

        if ($action === null || ! app(SubscriptionLifecycle::class)->cancelsTrialInTime($subscription, $action)) {
            return null;
        }

        return Formats::current()->date($subscription->trial_ends_on);
    }

    /**
     * What the person should read before confirming the action in the dialog.
     *
     * @return list<string>
     */
    #[Computed]
    public function warnings(): array
    {
        $action = $this->pendingAction;

        if ($action === null) {
            return [];
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $this->date) ?: null;

        return app(SubscriptionLifecycle::class)->warnings($this->model(), $action, $date);
    }

    public function render()
    {
        return $this->view()->title($this->row->name);
    }

    private function perform(LifecycleAction $action, ?DateTimeImmutable $date, SubscriptionLifecycle $lifecycle): void
    {
        try {
            $moved = $lifecycle->apply($this->model(), $action, $date);
        } catch (LifecycleException $exception) {
            $this->refuse($exception);

            return;
        }

        $this->pending = null;
        $this->date = '';
        $this->status = $this->doneMessage($action, $moved);

        Flux::modal('lifecycle')->close();

        $this->forgetWhatWasRead();
    }

    /**
     * Show a refusal: beside the date when it is about the date, otherwise at the top of the page.
     */
    private function refuse(LifecycleException $exception): void
    {
        if ($exception->isAboutTheDate() && $this->pending !== null) {
            $this->addError('date', $exception->userMessage());

            return;
        }

        $this->pending = null;
        Flux::modal('lifecycle')->close();

        $this->addError('lifecycle', $exception->userMessage());

        $this->forgetWhatWasRead();
    }

    private function doneMessage(LifecycleAction $action, Subscription $moved): string
    {
        $formats = Formats::current();
        $date = fn (?CarbonImmutable $day) => $day === null ? null : $formats->date($day);

        return match ($action) {
            LifecycleAction::Pause => __('Paused until :date.', ['date' => $date($moved->resume_on)]),
            // A Trial cancelled in time just stops with its free period, and one cancelled too late still pays the first period.
            LifecycleAction::Cancel => $moved->hasTrialTerms() && ! $moved->trial_converts
                ? __('Cancelled. It stops on :date and you will not be charged.', ['date' => $date($moved->trial_ends_on)])
                : __('Cancelled. It ends on :date.', ['date' => $date($moved->ends_on)]),
            LifecycleAction::End => __('Marked as ended.'),
            LifecycleAction::Resume => __('Resumed. It is active again.'),
            LifecycleAction::UndoCancel => $moved->status === \App\Enums\SubscriptionStatus::Trial
                ? __('Cancellation undone. It starts billing when the free period ends.')
                : __('Cancellation undone. It is active again.'),
            LifecycleAction::Activate => __('Marked as active.'),
        };
    }

    /**
     * Read the Subscription again for the rest of this request, because it has just changed.
     */
    private function forgetWhatWasRead(): void
    {
        unset($this->row, $this->visibilitySummary, $this->actions, $this->canChange, $this->canDelete, $this->canChangeLifecycle, $this->canCopy, $this->pendingAction, $this->asksForDate, $this->trialStopsOn, $this->warnings);
    }

    private function model(): Subscription
    {
        return $this->household->subscriptions()->readableBy(Auth::user(), $this->household)->with(['holder', 'category', 'paymentMethod', 'prices', 'tags', 'visibilityGrants'])->withMax('logo as logo_updated_at', 'updated_at')->findOrFail($this->subscriptionId);
    }
}; ?>

<section class="w-full max-w-2xl">
    @php($row = $this->row)

    <x-page-header :title="$row->name" :description="$row->price.' '.$row->cycle">
        <x-slot:logo>
            <x-subscription-logo :name="$row->name" :url="$row->logoUrl($household)" large />
        </x-slot:logo>

        @if ($this->canChange || $this->canDelete)
            <x-slot:actions>
                @if ($this->canChange)
                    <flux:button icon="pencil" :href="route('subscriptions.edit', [$household, $row->id])" wire:navigate data-test="subscription-edit-button">{{ __('Edit') }}</flux:button>
                @endif

                @if ($this->canDelete)
                    <flux:button icon="trash" variant="danger" wire:click="confirmDelete" data-test="subscription-delete-button">{{ __('Delete') }}</flux:button>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>

    <section id="lifecycle" tabindex="-1" aria-labelledby="lifecycle-heading" class="mb-6 space-y-4 rounded-xl border border-zinc-300 bg-surface p-4 focus:outline-hidden" data-test="subscription-lifecycle">
        <h2 id="lifecycle-heading" class="sr-only">{{ __('Status') }}</h2>

        <x-error-summary :only="['lifecycle']" />

        {{-- The status is a word and an icon, never a colour alone. --}}
        <p class="flex flex-wrap items-center gap-x-2 gap-y-1" data-test="subscription-status">
            <span class="inline-flex items-center gap-2 text-lg font-semibold">
                <flux:icon :name="$row->status->icon()" variant="mini" class="shrink-0" />
                {{ $row->status->label() }}
            </span>
            @if (filled($row->statusNote))
                <span class="text-muted" data-test="subscription-status-note">{{ $row->statusNote }}</span>
            @endif
        </p>

        @if ($this->actions !== [] || $this->canCopy)
            <div class="flex flex-wrap items-center gap-3" data-test="subscription-lifecycle-actions">
                @foreach ($this->actions as $action)
                    <flux:button wire:click="start('{{ $action->value }}')" :variant="$action->isFinal() ? 'danger' : 'filled'" data-test="lifecycle-{{ $action->value }}">{{ $action->label() }}</flux:button>
                @endforeach

                @if ($this->canCopy)
                    <flux:button icon="document-duplicate" variant="primary" :href="route('subscriptions.create', ['current_household' => $household, 'copy' => $row->id])" wire:navigate data-test="lifecycle-copy">{{ __('Copy as new') }}</flux:button>
                @endif
            </div>
        @endif

        {{-- Only when there is something to say, so that the panel has no empty gap (see docs/accessibility.md). --}}
        @if (filled($status))
            <x-status-message :message="$status" wire:key="lifecycle-status-{{ md5($status) }}" x-data x-init="$nextTick(() => $el.focus())" />
        @endif
    </section>

    <dl class="divide-y divide-zinc-300 rounded-xl border border-zinc-300 bg-surface" data-test="subscription-details">
        @php($lines = [
            ...($row->showsNextDate ? [$row->nextDateLabel => $row->nextDate] : []),
            __('Holder') => $row->holder,
            __('Category') => $row->category,
            __('Payment method') => $row->paymentMethod ?? __('None'),
            ...($this->canChange ? [__('Who can see this') => $this->visibilitySummary] : []),
            ...($row->tags !== [] ? [__('Tags') => implode(', ', $row->tags)] : []),
            __('Renews automatically') => $row->renewsAutomatically ? __('Yes') : __('No, you renew it by hand'),
            ...($row->commitmentTerm !== null ? [__('Minimum term') => $row->commitmentTerm, __('Fee if I cancel early') => $row->commitmentFee] : []),
        ])

        @foreach ($lines as $term => $detail)
            <div class="grid gap-1 p-4 sm:grid-cols-3">
                <dt class="text-sm text-muted">{{ $term }}</dt>
                <dd class="font-medium sm:col-span-2">{{ $detail }}</dd>
            </div>
        @endforeach

        @if (filled($row->url))
            <div class="grid gap-1 p-4 sm:grid-cols-3">
                <dt class="text-sm text-muted">{{ __('Web address') }}</dt>
                <dd class="font-medium break-all sm:col-span-2"><a href="{{ $row->url }}" target="_blank" rel="noopener noreferrer nofollow" class="text-accent underline">{{ $row->url }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></a></dd>
            </div>
        @endif

        @if (filled($row->notes))
            <div class="grid gap-1 p-4 sm:grid-cols-3">
                <dt class="text-sm text-muted">{{ __('Notes') }}</dt>
                <dd class="font-medium whitespace-pre-line break-words sm:col-span-2">{{ $row->notes }}</dd>
            </div>
        @endif
    </dl>

    {{-- Its stored Payments: a Household in Recorded mode, or one that has some left from when it was. --}}
    @if ($household->isRecorded() || $this->hasPayments)
        <livewire:payments-list :household="$household" :subscription="$row->id" />
    @endif

    <livewire:subscription-prices :household="$household" :subscription="$row->id" />

    <livewire:subscription-logo-panel :household="$household" :subscription="$row->id" />

    <p class="mt-10">
        <a href="{{ route('subscriptions.index', $household) }}" wire:navigate class="text-accent underline">{{ __('Back to all Subscriptions') }}</a>
    </p>

    @if ($this->canChangeLifecycle)
        @php($pending = $this->pendingAction)

        <flux:modal name="lifecycle" aria-labelledby="lifecycle-dialog-heading" focusable class="max-w-lg">
            @if ($pending)
                <form wire:submit="confirm" class="space-y-6" data-test="lifecycle-form">
                    <div>
                        <flux:heading id="lifecycle-dialog-heading" level="2" size="lg">
                            {{ match ($pending) {
                                \App\Enums\LifecycleAction::Pause => __('Pause :name?', ['name' => $row->name]),
                                \App\Enums\LifecycleAction::Cancel => __('Cancel :name?', ['name' => $row->name]),
                                default => __('Mark :name as ended?', ['name' => $row->name]),
                            } }}
                        </flux:heading>

                        <flux:subheading>
                            {{ match ($pending) {
                                \App\Enums\LifecycleAction::Pause => __('While it is paused it does not count as a cost. It becomes active again by itself on the day you choose.'),
                                \App\Enums\LifecycleAction::Cancel => $this->trialStopsOn !== null
                                    ? __('It stops on :date, when the free period ends. You will not be charged.', ['date' => $this->trialStopsOn])
                                    : __('It keeps counting as a cost until the day it ends, usually the end of what you have paid for. You can undo this until then.'),
                                default => __('It stops counting as a cost today. An ended Subscription is final: to start again, you copy it as a new one.'),
                            } }}
                        </flux:subheading>
                    </div>

                    <x-error-summary :only="['date']" prefix="lifecycle-" />

                    @if ($this->asksForDate)
                        <flux:input
                            id="lifecycle-date"
                            error:id="lifecycle-error-date"
                            {{-- Live, so that the expected fee below follows the date as it is changed. --}}
                            wire:model.live="date"
                            name="date"
                            type="date"
                            :label="$pending === \App\Enums\LifecycleAction::Pause ? __('Starts again on') : __('Ends on')"
                            :description="$pending === \App\Enums\LifecycleAction::Pause ? __('The day it becomes active again.') : __('The day it ends. It counts as a cost until then.')"
                            required
                            data-test="lifecycle-date"
                        />
                    @endif

                    {{-- A live region, so that a changed expected fee is read out when the date changes. --}}
                    <div role="status" class="space-y-2">
                        @foreach ($this->warnings as $warning)
                            <p class="rounded-lg bg-warning-surface p-3 text-sm font-medium text-warning" data-test="lifecycle-warning">{{ $warning }}</p>
                        @endforeach
                    </div>

                    <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                        <flux:modal.close>
                            <flux:button variant="filled">{{ __('Go back') }}</flux:button>
                        </flux:modal.close>

                        <flux:button :variant="$pending->isFinal() ? 'danger' : 'primary'" type="submit" data-test="lifecycle-confirm">
                            {{ match ($pending) {
                                \App\Enums\LifecycleAction::Pause => __('Pause it'),
                                \App\Enums\LifecycleAction::Cancel => __('Cancel it'),
                                default => __('Mark as ended'),
                            } }}
                        </flux:button>
                    </div>
                </form>
            @else
                {{-- Nothing is chosen while the dialog is closed; it still has the name it is labelled by. --}}
                <flux:heading id="lifecycle-dialog-heading" level="2" size="lg">{{ $row->name }}</flux:heading>
            @endif
        </flux:modal>
    @endif

    @if ($this->canDelete)
        <flux:modal name="delete-subscription" aria-labelledby="delete-subscription-heading" focusable class="max-w-lg">
            <form wire:submit="delete" class="space-y-6">
                <div>
                    <flux:heading id="delete-subscription-heading" level="2" size="lg">{{ __('Delete :name?', ['name' => $row->name]) }}</flux:heading>

                    <flux:subheading>{{ __('It is deleted for good, and the statistics of past months change with it, because what was paid for it no longer counts. This cannot be undone.') }}</flux:subheading>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Keep it') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" type="submit" data-test="confirm-delete-subscription-button">{{ __('Delete for good') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</section>
