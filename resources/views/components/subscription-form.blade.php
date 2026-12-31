<?php

use App\Actions\Subscriptions\SaveSubscription;
use App\Data\SubscriptionDetails;
use App\Data\TrialDetails;
use App\Enums\CycleUnit;
use App\Enums\SubscriptionStatus;
use App\Exceptions\SubscriptionException;
use App\Models\Household;
use App\Models\Member;
use App\Models\Subscription;
use App\Rules\SubscriptionRules;
use App\ValueObjects\Commitment;
use App\ValueObjects\EarlyCancellationFee;
use App\ValueObjects\Money;
use App\ValueObjects\Cycle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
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
     * Whether "More details" starts open: when changing a Subscription, or when something in it needs fixing.
     */
    public function opensDetails(): bool
    {
        return $this->subscriptionId !== null
            || $this->getErrorBag()->hasAny(['holderId', 'categoryId', 'paymentMethodId', 'url', 'notes', 'commitmentEndsOn', 'commitmentRenewalMonths', 'feeKind', 'feeValue']);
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

    private function subscription(int $id): Subscription
    {
        return $this->household->subscriptions()->with('prices')->findOrFail($id);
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

            <flux:checkbox id="renewsAutomatically" wire:model="renewsAutomatically" :label="__('Renews automatically')" :description="__('Switch this off for something you renew by hand, such as a domain name.')" data-test="subscription-renews-automatically" />

            <flux:input id="url" error:id="error-url" wire:model="url" type="url" :label="__('Web address')" :description="__('For example the page where you can cancel it.')" autocomplete="off" data-test="subscription-url" />

            <flux:textarea id="notes" error:id="error-notes" wire:model="notes" rows="3" :label="__('Notes')" data-test="subscription-notes" />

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
