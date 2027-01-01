<?php

use App\Actions\Subscriptions\SaveSubscription;
use App\Actions\Subscriptions\SyncSubscriptionTags;
use App\Data\SubscriptionDetails;
use App\Data\TrialDetails;
use App\Data\VisibilityChoice;
use App\Enums\CycleUnit;
use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Enums\Visibility;
use App\Exceptions\SubscriptionException;
use App\Models\Household;
use App\Models\Member;
use App\Models\Tag;
use App\Models\Subscription;
use App\Rules\ListItemRules;
use App\Rules\SubscriptionRules;
use App\ValueObjects\Commitment;
use App\ValueObjects\EarlyCancellationFee;
use App\ValueObjects\Money;
use App\ValueObjects\Cycle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\Intl\Currencies;

/**
 * Adds a Subscription, or changes one. Only the name, the price with its currency, how often it is paid and the next
 * payment date are asked up front; everything else sits under "More details" with a sensible default.
 */
new class extends Component {
    #[Locked]
    public Household $household;

    /**
     * The Subscription being changed; null when adding one.
     */
    #[Locked]
    public ?int $subscriptionId = null;

    public string $name = '';

    public string $price = '';

    public string $currency = '';

    public string $cycleCount = '1';

    public string $cycleUnit = 'month';

    public string $nextPaymentDate = '';

    public ?int $holderId = null;

    public ?int $categoryId = null;

    public ?int $paymentMethodId = null;

    public bool $renewsAutomatically = true;

    /**
     * Whether it is a free trial: asks the day it ends, the last day to cancel for free and what happens then, instead of
     * the next payment date. A Trial being changed stays one; the switch is only there when adding.
     */
    public bool $isTrial = false;

    public string $trialEndsOn = '';

    public string $trialCancelBy = '';

    /**
     * What happens when the free period ends: "converts" (starts billing) or "stops" (just stops).
     */
    public string $trialOutcome = 'converts';

    public string $url = '';

    public string $notes = '';

    /**
     * Who may see it: a Visibility, and for a Restricted one the Users (by id) and the roles (by name) it is also shared with.
     * Only someone who may change the Visibility sees or sends these (SubscriptionPolicy::changeVisibility).
     */
    public string $visibility = 'household';

    /**
     * @var list<string>
     */
    public array $visibilityUsers = [];

    /**
     * @var list<string>
     */
    public array $visibilityRoles = [];

    /**
     * The names of the Tags it carries, as chips, and what is being typed for the next one. A Tag the Household does not
     * have yet is made when the Subscription is saved. What was just added or removed is said aloud in $tagAnnouncement.
     *
     * @var list<string>
     */
    public array $tags = [];

    public string $tagInput = '';

    public string $tagAnnouncement = '';

    /**
     * The minimum term: the day it ends, for how many months it renews by itself (optional), and the fee for cancelling
     * inside it: none, a fixed amount or a share of the remaining payments, with the one value that kind needs.
     */
    public string $commitmentEndsOn = '';

    public string $commitmentRenewalMonths = '';

    public string $feeKind = 'none';

    public string $feeValue = '';

    /**
     * The currency a fixed fee is in. A new fee takes the currency of the price; one that was stored keeps its own, so
     * that saving something else after a Price change to another currency never re-reads the fee in it.
     */
    #[Locked]
    public ?string $feeCurrency = null;

    /**
     * The name of the ended Subscription this one is being copied from, when it is; shown so that it is clear where the
     * values come from.
     */
    #[Locked]
    public ?string $copiedFrom = null;

    /**
     * @param  int|null  $subscription  The Subscription to change
     * @param  int|null  $copy  An Ended Subscription to start a new one from
     */
    public function mount(Household $household, ?int $subscription = null, ?int $copy = null): void
    {
        $this->household = $household;

        if ($subscription === null) {
            Gate::authorize('create', [Subscription::class, $household]);

            $this->currency = $household->main_currency;
            $this->holderId = $this->ownMemberId();
            $this->categoryId = $household->fallbackCategory()->id;

            if ($copy !== null) {
                $this->fillFromEnded($this->subscription($copy));
            }

            return;
        }

        $model = $this->subscription($subscription);

        Gate::authorize('update', $model);

        $this->subscriptionId = $model->id;
        $this->name = $model->name;
        // The price valid today, from the history: the stored copy may be an hour behind a change that has just started.
        $current = $model->priceOn(CarbonImmutable::now($household->timezone));

        $this->price = $this->priceText($current);
        $this->currency = $current->currency;
        $this->cycleCount = (string) $model->cycle_count;
        $this->cycleUnit = $model->cycle_unit->value;
        $this->nextPaymentDate = $model->next_payment_date->format('Y-m-d');
        $this->holderId = $model->holder_id;
        $this->categoryId = $model->category_id;
        $this->paymentMethodId = $model->payment_method_id;
        $this->renewsAutomatically = $model->renews_automatically;
        $this->url = (string) $model->url;
        $this->notes = (string) $model->notes;
        $this->fillVisibility($model);
        $this->tags = $model->tags->map(fn (Tag $tag) => $tag->name)->sortBy(fn (string $name) => mb_strtolower($name))->values()->all();
        $this->fillCommitment($model->commitment());

        if ($model->hasTrialTerms()) {
            $this->isTrial = true;
            $this->trialEndsOn = $model->trial_ends_on->format('Y-m-d');
            $this->trialCancelBy = $model->trial_cancel_by?->format('Y-m-d') ?? $this->trialEndsOn;
            $this->trialOutcome = $model->trial_converts ? 'converts' : 'stops';
        }
    }

    /**
     * The last day to cancel starts as the day the free period ends, and follows it until it has been set apart.
     */
    public function updatingTrialEndsOn(string $value): void
    {
        if ($this->trialCancelBy === '' || $this->trialCancelBy === $this->trialEndsOn) {
            $this->trialCancelBy = $value;
        }
    }

    /**
     * Choosing the kind of fee again starts it afresh, in the currency of the price.
     */
    public function updatedFeeKind(): void
    {
        $this->feeCurrency = null;
    }

    /**
     * Put what is typed in the Tags field on the Subscription as a chip. A name that matches a Tag the Household has takes
     * that Tag's own spelling; a new one is only made when the Subscription is saved.
     */
    public function addTag(): void
    {
        $this->resetErrorBag('tagInput');
        $this->tagAnnouncement = '';

        $name = trim($this->tagInput);

        if ($name === '') {
            return;
        }

        $this->tagInput = $name;

        if ($problem = $this->tagProblem($name)) {
            $this->addError('tagInput', $problem);

            return;
        }

        $this->tagInput = '';

        $known = $this->householdTags->first(fn (Tag $tag) => Member::sameLabel($tag->name, $name));
        $name = $known?->name ?? $name;

        if ($chip = $this->chip($name)) {
            $this->tagAnnouncement = __(':name is already there.', ['name' => $chip]);

            return;
        }

        $this->tags[] = $name;
        $this->tagAnnouncement = __('Added the Tag :name.', ['name' => $name]);
    }

    /**
     * Take a chip off the Subscription. Nothing is deleted: the Tag stays in the Household.
     */
    public function removeTag(int $index): void
    {
        $name = $this->tags[$index] ?? null;

        if ($name === null) {
            return;
        }

        unset($this->tags[$index]);
        $this->tags = array_values($this->tags);
        $this->resetErrorBag('tagInput');
        $this->tagAnnouncement = __('Removed the Tag :name.', ['name' => $name]);

        // The button that was pressed is gone, so focus goes back to the field.
        $this->js("setTimeout(() => document.getElementById('tagInput')?.focus(), 50)");
    }

    /**
     * Why a name cannot be put on the Subscription as a Tag, or null when it can.
     */
    private function tagProblem(string $name): ?string
    {
        $validator = Validator::make(['tagInput' => $name], ['tagInput' => ListItemRules::tagName()], [], ['tagInput' => __('Tags')]);

        if ($validator->fails()) {
            return $validator->errors()->first();
        }

        if (! $this->hasTag($name) && count($this->tags) >= SyncSubscriptionTags::MAX) {
            return __('A Subscription can have up to :max Tags.', ['max' => SyncSubscriptionTags::MAX]);
        }

        // Making a Tag is managing the Household's Tags; choosing one it has needs only the right to change the Subscription.
        if (! $this->canManageTags && ! $this->householdTags->contains(fn (Tag $tag) => Member::sameLabel($tag->name, $name))) {
            return __('You can only choose Tags that already exist.');
        }

        return null;
    }

    /**
     * The chip that already goes by the name, spelled as it is on the Subscription.
     */
    private function chip(string $name): ?string
    {
        return collect($this->tags)->first(fn (string $tag) => Member::sameLabel($tag, $name));
    }

    private function hasTag(string $name): bool
    {
        return $this->chip($name) !== null;
    }

    public function save(SaveSubscription $save): void
    {
        $subscription = $this->subscriptionId === null ? null : $this->subscription($this->subscriptionId);

        $subscription === null
            ? Gate::authorize('create', [Subscription::class, $this->household])
            : Gate::authorize('update', $subscription);

        // Only someone who may choose any Holder can pick one; the others keep their own, or the Subscription's.
        if (! $this->canChooseHolder) {
            $this->holderId = $subscription?->holder_id ?? $this->ownMemberId();
        }

        // A Tag that was typed but not yet added is added now, so that pressing Save never loses it.
        if (trim($this->tagInput) !== '') {
            $this->addTag();

            if ($this->getErrorBag()->has('tagInput')) {
                return;
            }
        }

        // The chips are a public property, so they are read again as what they must be: the names of Tags.
        $this->tags = collect($this->tags)->filter(fn ($name) => is_string($name))->map(fn (string $name) => trim($name))->filter(fn (string $name) => $name !== '')
            ->unique(fn (string $name) => mb_strtolower($name))->values()->all();

        if (count($this->tags) > SyncSubscriptionTags::MAX) {
            $this->addError('tagInput', __('A Subscription can have up to :max Tags.', ['max' => SyncSubscriptionTags::MAX]));

            return;
        }

        foreach ($this->tags as $name) {
            if ($problem = $this->tagProblem($name)) {
                $this->addError('tagInput', $problem);

                return;
            }
        }

        // Someone who may not change who sees it keeps what it has; a new Subscription follows the Household's default.
        $canChangeVisibility = $this->canChangeVisibility;
        $this->visibilityUsers = $this->offered($this->visibilityUsers, $this->sharePeople->pluck('userId')->all());
        $this->visibilityRoles = $this->offered($this->visibilityRoles, array_map(fn (HouseholdRole $role) => $role->value, HouseholdRole::narrowedByVisibility()));

        // The rest of the minimum term only means something once there is a day it ends.
        $termGiven = filled($this->commitmentRenewalMonths) || $this->feeKind !== 'none';

        // Only a Trial can be changed as one, and only by choosing so when adding.
        if ($subscription !== null) {
            $this->isTrial = $subscription->hasTrialTerms();
        }

        if ($this->isTrial) {
            $this->trialCancelBy = $this->trialCancelBy === '' ? $this->trialEndsOn : $this->trialCancelBy;
            $this->nextPaymentDate = $this->trialEndsOn;
        }

        $validated = $this->validate([
            'name' => SubscriptionRules::name(),
            'price' => SubscriptionRules::price($this->currency),
            'currency' => SubscriptionRules::currency(),
            'cycleCount' => SubscriptionRules::cycleCount(),
            'cycleUnit' => SubscriptionRules::cycleUnit(),
            ...($this->isTrial ? [
                'trialEndsOn' => SubscriptionRules::trialEnd(CarbonImmutable::now($this->household->timezone)->format('Y-m-d'), $subscription?->ends_on?->format('Y-m-d'), $subscription?->trial_ends_on?->format('Y-m-d')),
                'trialCancelBy' => SubscriptionRules::trialCancelBy($this->trialEndsOn),
                'trialOutcome' => SubscriptionRules::trialOutcome(),
            ] : ['nextPaymentDate' => SubscriptionRules::nextPaymentDate()]),
            'holderId' => SubscriptionRules::holder($this->household),
            'categoryId' => SubscriptionRules::category($this->household),
            'paymentMethodId' => SubscriptionRules::paymentMethod($this->household),
            'url' => SubscriptionRules::url(),
            'notes' => SubscriptionRules::notes(),
            ...($canChangeVisibility ? ['visibility' => ['required', Rule::enum(Visibility::class)]] : []),
            'commitmentEndsOn' => SubscriptionRules::commitmentEnd($termGiven),
            'commitmentRenewalMonths' => SubscriptionRules::commitmentRenewalMonths(),
            'feeKind' => SubscriptionRules::feeKind(),
            ...match ($this->feeKind) {
                'fixed' => ['feeValue' => SubscriptionRules::feeAmount($this->feeCurrency ?? $this->currency)],
                'share' => ['feeValue' => SubscriptionRules::feeShare()],
                default => [],
            },
        ], ['commitmentEndsOn.required' => __('Enter the day the minimum term ends.')]);

        $details = new SubscriptionDetails(
            name: trim($validated['name']),
            price: SubscriptionRules::money($validated['price'], $validated['currency']),
            cycle: new Cycle((int) $validated['cycleCount'], CycleUnit::from($validated['cycleUnit'])),
            nextPaymentDate: new DateTimeImmutable($this->isTrial ? $validated['trialEndsOn'] : $validated['nextPaymentDate']),
            holderId: (int) $validated['holderId'],
            categoryId: $validated['categoryId'] === null ? null : (int) $validated['categoryId'],
            paymentMethodId: $validated['paymentMethodId'] === null ? null : (int) $validated['paymentMethodId'],
            notes: filled($validated['notes']) ? $validated['notes'] : null,
            url: filled($validated['url']) ? $validated['url'] : null,
            renewsAutomatically: $this->renewsAutomatically,
            commitment: $this->commitmentFrom($validated),
            trial: $this->isTrial ? new TrialDetails(
                endsOn: new DateTimeImmutable($validated['trialEndsOn']),
                cancelBy: new DateTimeImmutable($validated['trialCancelBy']),
                converts: $validated['trialOutcome'] === 'converts',
            ) : null,
            tagNames: $this->tags,
            visibility: $canChangeVisibility ? $this->visibilityChoice($validated['visibility'], $subscription) : null,
        );

        try {
            $saved = $subscription === null
                ? $save->create($this->household, $details)
                : $save->update($subscription, $details);
        } catch (SubscriptionException $exception) {
            $this->addError(match ($exception->reason) {
                SubscriptionException::HOLDER => 'holderId',
                SubscriptionException::CATEGORY => 'categoryId',
                default => 'paymentMethodId',
            }, $exception->userMessage());

            return;
        }

        session()->flash('confirmation', $subscription === null
            ? __(':name was added.', ['name' => $saved->name])
            : __('Saved.'));

        $this->redirectRoute('subscriptions.index', ['current_household' => $this->household->ulid], navigate: true);
    }

    #[Computed]
    public function canChooseHolder(): bool
    {
        return Gate::allows('assignHolder', [Subscription::class, $this->household]);
    }

    /**
     * Whether the person may choose who sees the Subscription: anyone adding one, and whoever may change this one.
     */
    #[Computed]
    public function canChangeVisibility(): bool
    {
        return $this->subscriptionId === null
            ? Gate::allows('create', [Subscription::class, $this->household])
            : Gate::allows('changeVisibility', $this->subscription($this->subscriptionId));
    }

    /**
     * The people a Restricted Subscription can be shared with one by one: the Household's Members who have a User and whose
     * role Visibility narrows (the others already see everything), by name.
     *
     * @return Collection<int, object{userId: int, label: string}>
     */
    #[Computed]
    public function sharePeople(): Collection
    {
        return $this->household->members()->whereNotNull('user_id')->with('user')->get()
            ->filter(fn (Member $member) => ($role = $member->user->householdRole($this->household)) !== null && in_array($role, HouseholdRole::narrowedByVisibility(), true))
            ->map(fn (Member $member) => (object) ['userId' => (int) $member->user_id, 'label' => $member->label()])
            ->sortBy(fn (object $person) => mb_strtolower($person->label))
            ->values();
    }

    /**
     * @return Collection<int, Member>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->household->members()->get()->sortBy(fn (Member $member) => mb_strtolower($member->label()))->values();
    }

    /**
     * @return Collection<int, \App\Models\Category>
     */
    #[Computed]
    public function categories(): Collection
    {
        return $this->household->categories()->get()
            ->sortBy(fn ($category) => [$category->is_fallback ? 1 : 0, mb_strtolower($category->name)])
            ->values();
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
     * @return Collection<int, Tag>
     */
    #[Computed]
    public function householdTags(): Collection
    {
        return $this->household->tags()->get()->sortBy(fn (Tag $tag) => mb_strtolower($tag->name))->values();
    }

    /**
     * The Household's Tags not yet on the Subscription, offered while typing.
     *
     * @return list<string>
     */
    #[Computed]
    public function tagSuggestions(): array
    {
        return $this->householdTags->map(fn (Tag $tag) => $tag->name)->reject(fn (string $name) => $this->hasTag($name))->values()->all();
    }

    /**
     * Whether a Tag the Household does not have yet can be made from here.
     */
    #[Computed]
    public function canManageTags(): bool
    {
        return Gate::allows('manageTags', $this->household);
    }

    /**
     * Whether "More details" starts open: when changing a Subscription, or when something in it needs fixing.
     */
    public function opensDetails(): bool
    {
        return $this->subscriptionId !== null
            || $this->getErrorBag()->hasAny(['holderId', 'categoryId', 'paymentMethodId', 'tagInput', 'url', 'notes', 'visibility', 'commitmentEndsOn', 'commitmentRenewalMonths', 'feeKind', 'feeValue']);
    }

    /**
     * Start from what an Ended Subscription was, and nothing else: its name, price, cycle, Category, Payment method,
     * Holder, notes and web address. The new one has its own dates and starts Active, with none of the old one's
     * history, and the first payment is today unless it is changed.
     */
    private function fillFromEnded(Subscription $ended): void
    {
        // Only an Ended one can be copied, and only by someone who may read it and add one.
        Gate::authorize('copy', $ended);
        abort_unless($ended->status === SubscriptionStatus::Ended, 404);

        $this->copiedFrom = $ended->name;
        $this->name = $ended->name;
        // The last price it had, in the currency it had it: only that carries over, not the history of changes.
        $last = $ended->priceOn($ended->ends_on ?? CarbonImmutable::now($this->household->timezone));

        $this->price = $this->priceText($last);
        $this->currency = $last->currency;
        $this->cycleCount = (string) $ended->cycle_count;
        $this->cycleUnit = $ended->cycle_unit->value;
        $this->nextPaymentDate = CarbonImmutable::now($this->household->timezone)->format('Y-m-d');
        $this->categoryId = $ended->category_id;
        $this->paymentMethodId = $ended->payment_method_id;
        $this->renewsAutomatically = $ended->renews_automatically;
        $this->url = (string) $ended->url;
        $this->notes = (string) $ended->notes;

        // Only someone who may choose any Holder keeps the old one; the others hold the copy themselves.
        if ($this->canChooseHolder) {
            $this->holderId = $ended->holder_id;
        }
    }

    /**
     * Put what the Subscription has on the form as it is typed.
     */
    private function fillCommitment(?Commitment $commitment): void
    {
        if ($commitment === null) {
            return;
        }

        $this->commitmentEndsOn = $commitment->endsOn->format('Y-m-d');
        $this->commitmentRenewalMonths = (string) $commitment->renewalMonths;
        $this->feeKind = $commitment->fee->kind();
        $this->feeCurrency = $commitment->fee->fixedAmount()?->currency;
        $this->feeValue = match ($this->feeKind) {
            'fixed' => $this->priceText($commitment->fee->fixedAmount()),
            'share' => (string) $commitment->fee->percent(),
            default => '',
        };
    }

    /**
     * Read the validated minimum term, or null when no end date was given.
     *
     * @param  array<string, mixed>  $validated
     */
    private function commitmentFrom(array $validated): ?Commitment
    {
        if (blank($validated['commitmentEndsOn'])) {
            return null;
        }

        return new Commitment(
            new DateTimeImmutable($validated['commitmentEndsOn']),
            filled($validated['commitmentRenewalMonths']) ? (int) $validated['commitmentRenewalMonths'] : null,
            match ($validated['feeKind']) {
                'fixed' => EarlyCancellationFee::fixed(SubscriptionRules::money($validated['feeValue'], $this->feeCurrency ?? $validated['currency'])),
                'share' => SubscriptionRules::share($validated['feeValue']),
                default => EarlyCancellationFee::none(),
            },
        );
    }

    /**
     * Put the Subscription's Visibility and the Users and roles it is shared with on the form.
     */
    private function fillVisibility(Subscription $subscription): void
    {
        $grants = $subscription->visibilityGrants;

        $this->visibility = $subscription->visibility->value;
        $this->visibilityUsers = $this->offered($grants->pluck('user_id')->filter()->map(fn ($id) => (string) $id)->all(), $this->sharePeople->pluck('userId')->all());
        $this->visibilityRoles = $this->offered($grants->pluck('role')->filter()->all(), array_map(fn (HouseholdRole $role) => $role->value, HouseholdRole::narrowedByVisibility()));
    }

    /**
     * Read the chosen Visibility, with the Users and roles it is shared with (only for a Restricted one).
     */
    private function visibilityChoice(string $visibility, ?Subscription $subscription): VisibilityChoice
    {
        // Someone it was shared with who has since become an Owner or an Editor is not on the picker, but the share is not
        // dropped by saving something else: it applies again if they become a Viewer or a Contributor.
        $offered = $this->sharePeople->pluck('userId')->map(fn ($id) => (string) $id)->all();
        $kept = $subscription?->visibilityGrants->pluck('user_id')->filter()->map(fn ($id) => (string) $id)->reject(fn (string $id) => in_array($id, $offered, true))->all() ?? [];

        return new VisibilityChoice(
            Visibility::from($visibility),
            array_map('intval', [...$this->visibilityUsers, ...$kept]),
            array_map(fn (string $role) => HouseholdRole::from($role), $this->visibilityRoles),
        );
    }

    /**
     * Keep what was sent only if it is something that was offered: the lists are public properties, so they are read again
     * as what they must be.
     *
     * @param  array<int, mixed>  $sent
     * @param  array<int, int|string>  $offered
     * @return list<string>
     */
    private function offered(array $sent, array $offered): array
    {
        $offered = array_map('strval', $offered);

        return array_values(array_unique(array_filter(array_map(fn ($value) => is_scalar($value) ? (string) $value : null, $sent), fn (?string $value) => $value !== null && in_array($value, $offered, true))));
    }

    /**
     * Get the Subscription, when the person may read it. One they may not is not found, exactly as one that does not exist.
     */
    private function subscription(int $id): Subscription
    {
        return $this->household->subscriptions()->readableBy(Auth::user(), $this->household)->with(['prices', 'tags', 'visibilityGrants'])->findOrFail($id);
    }

    private function ownMemberId(): ?int
    {
        return Auth::user()->members()->where('household_id', $this->household->id)->value('id');
    }

    /**
     * The price as it is typed: "9.99", without trailing zeros past the currency's decimals.
     */
    private function priceText(Money $price): string
    {
        $digits = Currencies::getFractionDigits($price->currency);
        $minor = (string) $price->minor;

        if ($digits === 0) {
            return $minor;
        }

        $minor = str_pad($minor, $digits + 1, '0', STR_PAD_LEFT);

        return substr($minor, 0, -$digits).'.'.substr($minor, -$digits);
    }
}; ?>

<form wire:submit="save" class="space-y-6" data-test="subscription-form">
    @if ($copiedFrom !== null)
        <p class="rounded-lg border border-zinc-300 bg-surface p-4 text-sm" data-test="subscription-copied-from">
            {{ __('Copied from :name, which has ended. Check the details and the date of the first payment. The new Subscription starts fresh.', ['name' => $copiedFrom]) }}
        </p>
    @endif

    <x-error-summary />

    <flux:input id="name" error:id="error-name" wire:model="name" :label="__('Name')" :description='__("For example \"Netflix\".")' required autocomplete="off" data-test="subscription-name" />

    <div class="grid gap-4 sm:grid-cols-2 sm:items-end">
        <flux:input id="price" error:id="error-price" wire:model="price" inputmode="decimal" :label="__('Price')" :description="__('What one payment costs.')" required autocomplete="off" data-test="subscription-price" />

        <flux:select id="currency" error:id="error-currency" wire:model="currency" :label="__('Currency')" required data-test="subscription-currency">
            @foreach (Currencies::getNames(app()->getLocale()) as $code => $currencyName)
                <flux:select.option :value="$code">{{ $code }} – {{ $currencyName }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <div class="grid gap-4 sm:grid-cols-2">
        <flux:input id="cycleCount" error:id="error-cycleCount" wire:model="cycleCount" type="number" min="1" max="365" inputmode="numeric" :label="__('Paid every')" required data-test="subscription-cycle-count" />

        <flux:select id="cycleUnit" error:id="error-cycleUnit" wire:model="cycleUnit" :label="__('Period')" required data-test="subscription-cycle-unit">
            <flux:select.option value="day">{{ __('Days') }}</flux:select.option>
            <flux:select.option value="week">{{ __('Weeks') }}</flux:select.option>
            <flux:select.option value="month">{{ __('Months') }}</flux:select.option>
            <flux:select.option value="year">{{ __('Years') }}</flux:select.option>
        </flux:select>
    </div>

    {{-- Quiet on purpose: one switch, and only when adding. A Trial that is being changed keeps its own fields.
         It is live (docs/accessibility.md) because switching it changes which fields the form asks for, and the end
         date is live because the cancel-by date follows it until it is set apart. --}}
    @if ($subscriptionId === null)
        <flux:switch id="isTrial" wire:model.live="isTrial" :label="__('This is a free trial')" :description="__('It costs nothing until the free period ends.')" align="left" data-test="subscription-is-trial" />
    @endif

    @if ($isTrial)
        <div class="space-y-6" data-test="subscription-trial-fields">
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input id="trialEndsOn" error:id="error-trialEndsOn" wire:model.live="trialEndsOn" type="date" :label="__('Free until')" :description="__('The day the free period ends. The first payment is on this day.')" required data-test="subscription-trial-ends-on" />

                <flux:input id="trialCancelBy" error:id="error-trialCancelBy" wire:model="trialCancelBy" type="date" :label="__('Cancel by')" :description="__('The last day to cancel without being charged. It starts as the day above.')" required data-test="subscription-trial-cancel-by" />
            </div>

            <flux:radio.group id="trialOutcome" wire:model="trialOutcome" :label="__('What happens when it ends?')" data-test="subscription-trial-outcome">
                <flux:radio value="converts" :label="__('Starts billing')" :description="__('It becomes an active Subscription and you pay for it.')" />
                <flux:radio value="stops" :label="__('Just stops')" :description="__('It ends by itself and you are never charged.')" />
            </flux:radio.group>
        </div>
    @else
        <flux:input id="nextPaymentDate" error:id="error-nextPaymentDate" wire:model="nextPaymentDate" type="date" :label="__('Next payment date')" :description="__('If you pay by hand, the day to renew it by.')" required data-test="subscription-next-payment-date" />
    @endif

    {{-- Everything else has a default. The panel stays closed on a new Subscription, and opens when it holds a problem. --}}
    <div x-data="{ more: @js($this->opensDetails()) }" x-effect="if (@js($this->opensDetails())) more = true" class="space-y-6">
        <flux:button type="button" variant="subtle" size="sm" icon="chevron-down" x-on:click="more = ! more" x-bind:aria-expanded="more.toString()" aria-controls="subscription-more-details" data-test="subscription-more-details">
            {{ __('More details') }}
        </flux:button>

        <div id="subscription-more-details" x-show="more" x-cloak class="space-y-6">
            @if ($this->canChooseHolder)
                <flux:select id="holderId" error:id="error-holderId" wire:model="holderId" :label="__('Holder')" :description="__('The Member in whose name it is held, who manages or cancels it.')" required data-test="subscription-holder">
                    @foreach ($this->members as $member)
                        <flux:select.option :value="$member->id">{{ $member->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            <flux:select id="categoryId" error:id="error-categoryId" wire:model="categoryId" :label="__('Category')" data-test="subscription-category">
                @foreach ($this->categories as $category)
                    <flux:select.option :value="$category->id">{{ $category->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select id="paymentMethodId" error:id="error-paymentMethodId" wire:model="paymentMethodId" :label="__('Payment method')" data-test="subscription-payment-method">
                <flux:select.option value="">{{ __('None') }}</flux:select.option>
                @foreach ($this->paymentMethods as $method)
                    <flux:select.option :value="$method->id">{{ $method->name }}</flux:select.option>
                @endforeach
            </flux:select>

            {{-- Tags are chips: type one and press Enter (or Add), pick one the Household has from the suggestions, and remove one
                 with its own button. Everything is a real control, so it works by keyboard, and the list says in words what
                 changed. There is no colour to tell Tags apart. --}}
            <div class="space-y-3" data-test="subscription-tags">
                <flux:input id="tagInput" error:id="error-tagInput" wire:model="tagInput" wire:keydown.enter.prevent="addTag" list="subscription-tag-suggestions" :label="__('Tags')" :description="__('Free labels to group Subscriptions across Categories. Type one and press Enter.')" autocomplete="off" data-test="subscription-tag-input" />

                <datalist id="subscription-tag-suggestions">
                    @foreach ($this->tagSuggestions as $suggestion)
                        <option value="{{ $suggestion }}"></option>
                    @endforeach
                </datalist>

                <flux:button type="button" variant="filled" size="sm" icon="plus" wire:click="addTag" data-test="subscription-tag-add">{{ __('Add Tag') }}</flux:button>

                @if ($tags !== [])
                    <ul class="flex flex-wrap gap-2" aria-label="{{ __('Tags on this Subscription') }}" data-test="subscription-tag-chips">
                        @foreach ($tags as $index => $tag)
                            <li wire:key="tag-{{ md5($tag) }}" class="flex items-center gap-1 rounded-full border border-zinc-300 bg-surface ps-3 text-sm" data-test="subscription-tag-chip">
                                <span class="break-words">{{ $tag }}</span>
                                <button type="button" wire:click="removeTag({{ $index }})" class="flex size-11 items-center justify-center rounded-full" aria-label="{{ __('Remove the Tag :name', ['name' => $tag]) }}" data-test="subscription-tag-remove">
                                    <flux:icon name="x-mark" variant="mini" />
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                {{-- Said aloud when a Tag is added or removed: a screen reader would not otherwise know the list changed. --}}
                <p role="status" class="sr-only" data-test="subscription-tag-announcement">{{ $tagAnnouncement }}</p>
            </div>

            <flux:checkbox id="renewsAutomatically" wire:model="renewsAutomatically" :label="__('Renews automatically')" :description="__('Switch this off for something you renew by hand, such as a domain name.')" data-test="subscription-renews-automatically" />

            <flux:input id="url" error:id="error-url" wire:model="url" type="url" :label="__('Web address')" :description="__('For example the page where you can cancel it.')" autocomplete="off" data-test="subscription-url" />

            <flux:textarea id="notes" error:id="error-notes" wire:model="notes" rows="3" :label="__('Notes')" data-test="subscription-notes" />

            {{-- Who may see it. Three plain choices; the picker only appears for Restricted. Live, because the choice changes what is asked. --}}
            @if ($this->canChangeVisibility)
                <div class="space-y-4" data-test="subscription-visibility">
                    <flux:radio.group id="visibility" wire:model.live="visibility" :label="__('Who can see this')" data-test="subscription-visibility-choice">
                        @foreach (\App\Enums\Visibility::cases() as $choice)
                            <flux:radio :value="$choice->value" :label="$choice->label()" :description="$choice->description($household->default_visibility)" data-test="subscription-visibility-{{ $choice->value }}" />
                        @endforeach
                    </flux:radio.group>

                    @if ($visibility === \App\Enums\Visibility::Restricted->value)
                        <fieldset class="space-y-4 rounded-xl border border-zinc-300 p-4" data-test="subscription-visibility-picker">
                            <legend class="px-1 text-base font-semibold">{{ __('Also let these people see it') }}</legend>

                            <p class="text-sm text-muted">{{ __('Owners, Editors and the Holder can always see it. Someone who cannot see it gets no page, no reminder and no place in any total.') }}</p>

                            @if ($this->sharePeople->isNotEmpty())
                                <flux:checkbox.group wire:model="visibilityUsers" :label="__('People')" data-test="subscription-visibility-users">
                                    @foreach ($this->sharePeople as $person)
                                        <flux:checkbox :value="$person->userId" :label="$person->label" data-test="subscription-visibility-user" />
                                    @endforeach
                                </flux:checkbox.group>
                            @endif

                            <flux:checkbox.group wire:model="visibilityRoles" :label="__('Everyone with a role')" data-test="subscription-visibility-roles">
                                @foreach (\App\Enums\HouseholdRole::narrowedByVisibility() as $role)
                                    <flux:checkbox :value="$role->value" :label="$role->label()" :description="$role->description()" data-test="subscription-visibility-role" />
                                @endforeach
                            </flux:checkbox.group>
                        </fieldset>
                    @endif
                </div>
            @endif

            {{-- A quiet section: nothing here is needed, and the fee is only asked for once a kind is chosen. --}}
            <fieldset class="space-y-4 rounded-xl border border-zinc-300 p-4" data-test="subscription-minimum-term">
                <legend class="px-1 text-base font-semibold">{{ __('Minimum term') }}</legend>

                <p class="text-sm text-muted">{{ __('Some plans cannot be cancelled for free before a certain day. Leave this empty if yours can.') }}</p>

                <flux:input id="commitmentEndsOn" error:id="error-commitmentEndsOn" wire:model="commitmentEndsOn" type="date" :label="__('Minimum term ends on')" data-test="subscription-commitment-ends-on" />

                <flux:input id="commitmentRenewalMonths" error:id="error-commitmentRenewalMonths" wire:model="commitmentRenewalMonths" type="number" min="1" max="120" inputmode="numeric" :label="__('Renews automatically for … months')" :description="__('Optional. Leave empty if it does not renew by itself.')" data-test="subscription-commitment-renewal-months" />

                <flux:radio.group id="feeKind" wire:model.live="feeKind" :label="__('Fee if I cancel early')" data-test="subscription-fee-kind">
                    <flux:radio value="none" :label="__('None')" />
                    <flux:radio value="fixed" :label="__('A fixed amount')" />
                    <flux:radio value="share" :label="__('A share of the remaining payments')" />
                </flux:radio.group>

                @if ($feeKind === 'fixed')
                    <flux:input id="feeValue" error:id="error-feeValue" wire:model="feeValue" inputmode="decimal" :label="__('Fee')" :description="__('In :currency.', ['currency' => $feeCurrency ?? $currency])" autocomplete="off" data-test="subscription-fee-value" />
                @elseif ($feeKind === 'share')
                    <flux:input id="feeValue" error:id="error-feeValue" wire:model="feeValue" inputmode="decimal" :label="__('Share, in percent')" :description="__('Use 100 if cancelling early means paying everything that is left.')" autocomplete="off" data-test="subscription-fee-value" />
                @endif

                <p class="text-sm text-muted">{{ __('The fee is only a warning when you cancel. It is never added to your totals.') }}</p>
            </fieldset>
        </div>
    </div>

    <div class="flex items-center gap-4">
        <flux:button variant="primary" type="submit" data-test="subscription-save">{{ $subscriptionId === null ? __('Add Subscription') : __('Save') }}</flux:button>

        <flux:button variant="filled" :href="route('subscriptions.index', $household)" wire:navigate data-test="subscription-cancel">{{ __('Cancel') }}</flux:button>
    </div>
</form>
