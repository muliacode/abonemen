<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use App\Enums\CycleUnit;
use App\Enums\HouseholdPermission;
use App\Enums\HouseholdVisibility;
use App\Enums\PermissionScope;
use App\Enums\SubscriptionStatus;
use App\Enums\Visibility;
use App\ValueObjects\Commitment;
use App\ValueObjects\Cycle;
use App\ValueObjects\EarlyCancellationFee;
use App\ValueObjects\Money;
use App\ValueObjects\PriceHistory;
use App\ValueObjects\PricePoint;
use Carbon\CarbonImmutable;
use Database\Factories\SubscriptionFactory;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A recurring service, held by exactly one Member, paid on a cycle in a currency.
 *
 * The name, notes, URL and price are stored protected, so they cannot be searched, sorted or summed in SQL: load the
 * Household's Subscriptions and do that in memory (see ADR 0010). The currency, cycle, dates and status are plain.
 *
 * @property int $id
 * @property int $household_id
 * @property int $holder_id
 * @property int $category_id
 * @property int|null $payment_method_id
 * @property string $name
 * @property string|null $notes
 * @property string|null $url
 * @property int $price_minor
 * @property string $currency
 * @property int $cycle_count
 * @property CycleUnit $cycle_unit
 * @property CarbonImmutable $next_payment_date
 * @property CarbonImmutable $cycle_start_date
 * @property bool $renews_automatically
 * @property SubscriptionStatus $status
 * @property Visibility $visibility
 * @property CarbonImmutable|null $resume_on
 * @property CarbonImmutable|null $ends_on
 * @property CarbonImmutable|null $commitment_ends_on
 * @property int|null $commitment_renewal_months
 * @property array<string, int|string>|null $commitment_fee
 * @property CarbonImmutable|null $trial_ends_on
 * @property CarbonImmutable|null $trial_cancel_by
 * @property bool $trial_converts
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Household $household
 * @property-read Member $holder
 * @property-read Category $category
 * @property-read PaymentMethod|null $paymentMethod
 * @property-read Collection<int, Tag> $tags
 * @property-read Collection<int, SubscriptionPrice> $prices
 * @property-read Collection<int, Payment> $payments
 * @property-read SubscriptionLogo|null $logo
 * @property-read Collection<int, VisibilityGrant> $visibilityGrants
 */
#[Fillable([
    'household_id', 'holder_id', 'category_id', 'payment_method_id', 'name', 'notes', 'url', 'price_minor', 'currency',
    'cycle_count', 'cycle_unit', 'next_payment_date', 'cycle_start_date', 'renews_automatically', 'status', 'resume_on', 'ends_on',
    'commitment_ends_on', 'commitment_renewal_months', 'commitment_fee',
    'trial_ends_on', 'trial_cancel_by', 'trial_converts', 'visibility',
])]
class Subscription extends Model implements HoldsWaitingProtectedValues
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory, HasWaitingProtectedValues;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'name' => ProtectedAttribute::class,
            'notes' => ProtectedAttribute::class,
            'url' => ProtectedAttribute::class,
            'price_minor' => ProtectedAttribute::class.':household,,int',
            'cycle_unit' => CycleUnit::class,
            'next_payment_date' => 'date',
            'cycle_start_date' => 'date',
            'renews_automatically' => 'boolean',
            'status' => SubscriptionStatus::class,
            'visibility' => Visibility::class,
            'resume_on' => 'date',
            'ends_on' => 'date',
            'commitment_ends_on' => 'date',
            'commitment_renewal_months' => 'integer',
            'commitment_fee' => ProtectedAttribute::class.':household,,json',
            'trial_ends_on' => 'date',
            'trial_cancel_by' => 'date',
            'trial_converts' => 'boolean',
        ];
    }

    /**
     * Get how often it is paid.
     */
    public function cycle(): Cycle
    {
        return new Cycle($this->cycle_count, $this->cycle_unit);
    }

    /**
     * Get what one payment costs, as stored: the price that was valid when the stored price was last brought up to date.
     *
     * That is today's price, kept in step with the price history when a Price change is recorded and every hour by
     * `subscriptions:sync-prices`. To add up money or to ask about any other date, use priceOn() instead.
     */
    public function price(): Money
    {
        return Money::ofMinor($this->price_minor, $this->currency);
    }

    /**
     * Get the full price history: the first price and every Price change after it.
     *
     * This is the one place to ask what the price and currency were, or will be, on a date. A Subscription without any
     * recorded step falls back to its stored price from the day its cycle began.
     */
    public function priceHistory(): PriceHistory
    {
        $points = $this->prices->map(fn (SubscriptionPrice $step) => $step->point())->all();

        return new PriceHistory($points === [] ? [new PricePoint($this->cycle_start_date, $this->price())] : $points);
    }

    /**
     * Get what one payment costs on the date, in the currency valid then.
     */
    public function priceOn(DateTimeInterface $date): Money
    {
        return $this->priceHistory()->on($date);
    }

    /**
     * Get its Commitment (the minimum term), or null when it has none.
     */
    public function commitment(): ?Commitment
    {
        if ($this->commitment_ends_on === null) {
            return null;
        }

        return new Commitment(
            new DateTimeImmutable($this->commitment_ends_on->format('Y-m-d')),
            $this->commitment_renewal_months,
            $this->commitment_fee === null ? EarlyCancellationFee::none() : EarlyCancellationFee::fromArray($this->commitment_fee),
        );
    }

    /**
     * Get what ending on the date is expected to cost in early-cancellation fee, or null when there is no Commitment
     * or the amount is not known (a share of payments in more than one currency).
     *
     * This is information to show before cancelling, and the one way to ask for it. It is never added to a price, a
     * payment or a total: nothing that adds up money reads the Commitment.
     */
    public function expectedEarlyCancellationFee(DateTimeInterface $endsOn): ?Money
    {
        return $this->commitment()?->expectedFee(
            $this->cycle(),
            new DateTimeImmutable($this->cycle_start_date->format('Y-m-d')),
            $this->priceHistory(),
            new DateTimeImmutable($endsOn->format('Y-m-d')),
        );
    }

    /**
     * Get the dates on or after the day by which it must be cancelled to avoid being charged for the next period, each
     * under the name of what sets it, so that a list can say why. Empty when nothing is ahead or it can no longer be cancelled.
     *
     * - 'commitment': the commitment end date, while it is today or still ahead.
     * - 'trial': the cancel-by date of a Trial that will start billing, while it is today or still ahead.
     *
     * "Needs action" and Reminders ask this one method and take the earliest.
     *
     * @return array<string, CarbonImmutable>
     */
    public function cancelByDates(CarbonImmutable $today): array
    {
        if (! in_array($this->status, [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::Paused], true)) {
            return [];
        }

        $dates = [];

        if ($this->commitment_ends_on !== null && $this->commitment_ends_on->format('Y-m-d') >= $today->format('Y-m-d')) {
            $dates['commitment'] = $this->commitment_ends_on;
        }

        if ($this->willConvert() && $this->trial_cancel_by !== null && $this->trial_cancel_by->format('Y-m-d') >= $today->format('Y-m-d')) {
            $dates['trial'] = $this->trial_cancel_by;
        }

        return $dates;
    }

    /**
     * Keep only the Subscriptions the User may read in the Household: the one definition of "visible" (ADR 0002, 0029).
     *
     * Every list, total, search, export, Reminder and page starts from this, so no read path can leave it out. It follows the
     * scopes of their data.read permission:
     *
     * - `all` reads everything, Restricted ones included: that is the permission to see Restricted Subscriptions, which the
     *   Owner and Editor roles hold.
     * - `visible` reads what the Subscription's Visibility lets them: the ones they hold, the ones visible to everyone (or
     *   following a Household default that is), and the Restricted ones shared with them or with their role.
     * - `own` reads only the ones they hold.
     *
     * Without any of them, or outside the Household, none. SubscriptionPolicy::view asks this same scope, so a page and a list
     * can never disagree.
     *
     * @param  Builder<static>  $query
     */
    public function scopeReadableBy(Builder $query, User $user, Household $household): void
    {
        $scopes = $user->householdPermissionScopes($household, HouseholdPermission::ReadData);

        $query->where($this->qualifyColumn('household_id'), $household->getKey());

        if (in_array(PermissionScope::All, $scopes, true)) {
            return;
        }

        if (in_array(PermissionScope::Visible, $scopes, true)) {
            $query->where(fn (Builder $query) => $query
                ->whereIn('holder_id', $user->members()->where('household_id', $household->getKey())->select('id'))
                ->orWhere('visibility', Visibility::Everyone)
                ->orWhere(fn (Builder $query) => $query
                    ->where('visibility', Visibility::HouseholdDefault)
                    ->whereIn('household_id', Household::query()->where('default_visibility', HouseholdVisibility::Everyone)->select('id')))
                ->orWhere(fn (Builder $query) => $query
                    ->where('visibility', Visibility::Restricted)
                    ->whereHas('visibilityGrants', fn (Builder $grants) => $grants->where(fn (Builder $grant) => $grant
                        ->where('user_id', $user->getKey())
                        ->when($user->householdRole($household), fn (Builder $grant, $role) => $grant->orWhere('role', $role->value))))));

            return;
        }

        if (in_array(PermissionScope::Own, $scopes, true)) {
            $query->whereIn('holder_id', $user->members()->where('household_id', $household->getKey())->select('id'));

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * Whether the User reads every Subscription of the Household, so that nothing is left out of what they see.
     *
     * A view that covers less than that says so ("Showing the subscriptions you can see").
     */
    public static function everythingIsReadableBy(User $user, Household $household): bool
    {
        return in_array(PermissionScope::All, $user->householdPermissionScopes($household, HouseholdPermission::ReadData), true);
    }

    /**
     * Get who a Restricted Subscription is shared with besides the roles that see everything and its Holder.
     *
     * @return HasMany<VisibilityGrant, $this>
     */
    public function visibilityGrants(): HasMany
    {
        return $this->hasMany(VisibilityGrant::class);
    }

    /**
     * Keep only the Subscriptions that count as a cost on the day: Active ones, and Cancelled ones until their "ends on" date.
     *
     * Trials, Paused and Ended ones never count. The day is a plain date in the Household's own time zone.
     *
     * @param  Builder<static>  $query
     */
    public function scopeCountingAsCostOn(Builder $query, CarbonImmutable $day): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('status', SubscriptionStatus::Active)
            ->orWhere(fn (Builder $query) => $query->where('status', SubscriptionStatus::Cancelled)->whereDate('ends_on', '>', $day->format('Y-m-d'))));
    }

    /**
     * Whether it counts as a cost on the day; the same rule as scopeCountingAsCostOn.
     */
    public function countsAsCostOn(CarbonImmutable $day): bool
    {
        return match ($this->status) {
            SubscriptionStatus::Active => true,
            SubscriptionStatus::Cancelled => $this->ends_on !== null && $this->ends_on->format('Y-m-d') > $day->format('Y-m-d'),
            default => false,
        };
    }

    /**
     * Whether it is charged on the day: the same as countsAsCostOn, except that a Trial set to start billing is charged
     * from the day its free period ends, even when the hourly lifecycle run has not made it Active yet.
     *
     * Recorded mode asks this to know which days make a Due Payment (ADR 0019), so that the first payment of a Trial is
     * never lost to the order two scheduled commands run in. A Trial cancelled too late is charged its first period, up
     * to its "ends on" date.
     */
    public function isChargedOn(CarbonImmutable $day): bool
    {
        if ($this->status !== SubscriptionStatus::Trial) {
            return $this->countsAsCostOn($day);
        }

        if (! $this->hasTrialTerms() || ! $this->trial_converts) {
            return false;
        }

        $date = $day->format('Y-m-d');

        return $date >= $this->trial_ends_on->format('Y-m-d') && ($this->ends_on === null || $date < $this->ends_on->format('Y-m-d'));
    }

    /**
     * Get the days it falls due on from the first day to the last, both included, whatever its status is.
     *
     * An automatically renewing one is due on its cycle, counted from the day the cycle began; one that is renewed by hand
     * has a single date, its "renew by" date. Whether the day is charged is a separate question (isChargedOn,
     * countsAsCostOn).
     *
     * @return list<CarbonImmutable>
     */
    public function paymentDatesIn(CarbonImmutable $first, CarbonImmutable $last): array
    {
        if (! $this->renews_automatically) {
            $dates = [CarbonImmutable::parse($this->next_payment_date->format('Y-m-d'))];
        } else {
            $dates = array_map(
                fn (DateTimeImmutable $date) => CarbonImmutable::parse($date->format('Y-m-d')),
                $this->cycle()->datesInRange($this->cycle_start_date, $first, $last->addDay()),
            );
        }

        return array_values(array_filter($dates, fn (CarbonImmutable $date) => $date >= $first && $date <= $last));
    }

    /**
     * Whether it is a Trial that has its dates (ADR 0015). A Trial without them behaves as a plain status.
     */
    public function hasTrialTerms(): bool
    {
        return $this->status === SubscriptionStatus::Trial && $this->trial_ends_on !== null;
    }

    /**
     * Whether a Trial will turn into an ordinary paying Subscription when its free period ends: it starts billing and has
     * not been cancelled. The line "will convert" on the dashboard (#18) is made of these.
     */
    public function willConvert(): bool
    {
        return $this->hasTrialTerms() && $this->trial_converts && $this->ends_on === null;
    }

    /**
     * Get what the first payment after the free period costs, in the currency valid on the day it ends, or null when
     * nothing will be charged: it is not a Trial, or it was set to just stop, or was cancelled in time.
     *
     * A Trial cancelled after its cancel-by date still has this first payment to make.
     */
    public function firstPaidPrice(): ?Money
    {
        return $this->hasTrialTerms() && $this->trial_converts ? $this->priceOn($this->trial_ends_on) : null;
    }

    /**
     * Whether the User holds it, through their own Member.
     */
    public function isHeldBy(User $user): bool
    {
        return $user->members()->whereKey($this->holder_id)->exists();
    }

    /**
     * Get the Household this Subscription belongs to.
     *
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * Get the Member who holds it.
     *
     * @return BelongsTo<Member, $this>
     */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'holder_id');
    }

    /**
     * Get the steps of the price history, oldest first. Load them with the Subscriptions you ask a price of.
     *
     * @return HasMany<SubscriptionPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(SubscriptionPrice::class)->orderBy('effective_from')->orderBy('id');
    }

    /**
     * Get the stored Payments of this Subscription (Recorded mode), oldest first.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('due_on')->orderBy('id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<PaymentMethod, $this>
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * Get its Tags. They are the Household's own, so a Tag is never read from here without its Household.
     *
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'subscription_tag');
    }

    /**
     * Get its logo, if it has one. The picture is protected and large: to only know whether there is one, and which one,
     * ask for the logo_updated_at column with withMax('logo as logo_updated_at', 'updated_at') instead of loading it.
     *
     * @return HasOne<SubscriptionLogo, $this>
     */
    public function logo(): HasOne
    {
        return $this->hasOne(SubscriptionLogo::class);
    }
}
