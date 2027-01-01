<?php

namespace App\Models;

use App\Actions\Households\SeedCategories;
use App\Casts\ProtectedAttribute;
use App\Concerns\HasWaitingProtectedValues;
use App\Contracts\HoldsWaitingProtectedValues;
use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\TrackingMode;
use Carbon\CarbonImmutable;
use Database\Factories\HouseholdFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property string $main_currency
 * @property string $timezone
 * @property int|null $reminder_lead_days
 * @property TrackingMode $tracking_mode
 * @property HouseholdVisibility $default_visibility
 * @property CarbonImmutable|null $recorded_since
 * @property CarbonImmutable|null $payments_through
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Member> $members
 * @property-read Collection<int, Category> $categories
 * @property-read Collection<int, PaymentMethod> $paymentMethods
 * @property-read Collection<int, Tag> $tags
 * @property-read Collection<int, Subscription> $subscriptions
 * @property-read Collection<int, Payment> $payments
 */
#[Fillable(['name', 'main_currency', 'timezone', 'reminder_lead_days', 'tracking_mode', 'recorded_since', 'payments_through', 'default_visibility'])]
#[Hidden(['data_key'])]
class Household extends Model implements HoldsWaitingProtectedValues
{
    /** @use HasFactory<HouseholdFactory> */
    use HasFactory, HasWaitingProtectedValues;

    /**
     * A new Household is Projected until an Owner chooses Recorded, also before it has been read back from the database.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'tracking_mode' => TrackingMode::Projected,
        'default_visibility' => HouseholdVisibility::Everyone,
    ];

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Household $household) {
            $household->ulid ??= (string) Str::ulid();
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'name' => ProtectedAttribute::class,
            'tracking_mode' => TrackingMode::class,
            'default_visibility' => HouseholdVisibility::class,
            'recorded_since' => 'date',
            'payments_through' => 'date',
        ];
    }

    /**
     * Get the people in this household.
     *
     * @return HasMany<Member, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    /**
     * Get the Invites made for this household.
     *
     * @return HasMany<Invite, $this>
     */
    public function invites(): HasMany
    {
        return $this->hasMany(Invite::class);
    }

    /**
     * Get the Categories Subscriptions can be grouped in.
     *
     * @return HasMany<Category, $this>
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /**
     * Get the Payment methods Subscriptions can be paid with.
     *
     * @return HasMany<PaymentMethod, $this>
     */
    public function paymentMethods(): HasMany
    {
        return $this->hasMany(PaymentMethod::class);
    }

    /**
     * Get the Tags: free labels Subscriptions can carry.
     *
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /**
     * Get the Budgets: monthly amounts for the whole Household, a Category or a Member. Read them through Budget::visibleTo.
     *
     * @return HasMany<Budget, $this>
     */
    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    /**
     * Get the Subscriptions of this household.
     *
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Get the Payments stored for this household's Subscriptions. There are none until it has been in Recorded mode, and
     * they are kept for good when it goes back to Projected.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Whether its payments are stored and confirmed one by one (ADR 0004), rather than only worked out from the cycle.
     */
    public function isRecorded(): bool
    {
        return $this->tracking_mode === TrackingMode::Recorded;
    }

    /**
     * Get the Due Payments that should have been confirmed before today, on the Household's own calendar day, oldest first.
     *
     * This is what overdue-payment Reminders and the "needs action" list ask. It holds every Subscription of the Household:
     * narrow it to what a person may read with Payment::readableBy. A Payment due today is not overdue yet.
     *
     * @return Collection<int, Payment>
     */
    public function overduePayments(?DateTimeInterface $now = null): Collection
    {
        return $this->payments()->overdueOn($this->today($now))->with('subscription.prices')->orderBy('due_on')->orderBy('id')->get();
    }

    /**
     * Get today in the Household's own time zone: the day dates are read against, as a date at midnight.
     */
    public function today(?DateTimeInterface $now = null): CarbonImmutable
    {
        return ($now ? CarbonImmutable::instance($now) : CarbonImmutable::now())->setTimezone($this->timezone)->startOfDay();
    }

    /**
     * Get how many days before an event the Household wants to hear about it: when "needs action" lists it and when
     * Reminders are sent.
     *
     * The Owner's own choice, or the platform default (3 days) until they make one. Nothing that asks keeps its own number.
     */
    public function reminderLeadDays(): int
    {
        return $this->reminder_lead_days ?? (int) config('abonemen.reminder_lead_days');
    }

    /**
     * Get the Category that Subscriptions without one fall back to, making it when the Household has none yet.
     *
     * New Households are seeded with it (see SeedCategories), so making it here only catches a Household from before
     * Categories existed.
     */
    public function fallbackCategory(): Category
    {
        return $this->categories()->where('is_fallback', true)->first()
            ?? app(SeedCategories::class)->fallback($this);
    }

    /**
     * Hold every other change to this household's Categories, Payment methods or Tags back until the current transaction ends.
     *
     * Their names are protected, so a name being unique is checked in memory, and changes must not interleave. Call it
     * first inside a transaction.
     */
    public function lockLists(): void
    {
        static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Hold every other change to this household's Members back until the current transaction ends.
     *
     * Rules about the Members as a whole (a unique label, always an Owner) are checked in memory, so changes must
     * not interleave. Call it first inside a transaction.
     */
    public function lockMembers(): void
    {
        static::lockMembersOf($this->getKey());
    }

    /**
     * Do the same for a household known only by its id, as the first statement of a transaction.
     *
     * Everything read after this sees what other changes committed while this one waited. Reading anything first,
     * even a relation, can fix the transaction's view before the lock is taken (MySQL's default isolation level), so
     * code that decides from a row it reads takes this lock before reading it.
     */
    public static function lockMembersOf(int $id): self
    {
        return static::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Whether the given Member is the only one whose User holds the Owner role here.
     *
     * Such a Member can be neither demoted nor removed: the Household would be left without an Owner who can sign in.
     */
    public function isOnlyOwner(Member $member): bool
    {
        return $member->user?->householdRole($this) === HouseholdRole::Owner && ! $this->hasOwnerOtherThan($member);
    }

    /**
     * Whether a User other than the given Member's holds the Owner role here.
     */
    public function hasOwnerOtherThan(Member $member): bool
    {
        return $this->members()
            ->whereNotNull('user_id')
            ->whereKeyNot($member->getKey())
            ->with('user')
            ->get()
            ->contains(fn (Member $other) => $other->user->householdRole($this) === HouseholdRole::Owner);
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
