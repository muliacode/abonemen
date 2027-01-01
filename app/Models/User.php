<?php

namespace App\Models;

use App\Casts\ProtectedAttribute;
use App\Concerns\HasHouseholds;
use App\Enums\DateFormat;
use App\Enums\Locale;
use App\Enums\NumberFormat;
use App\Enums\ResetLinkStatus;
use App\Enums\Theme;
use App\Enums\TimeFormat;
use App\Enums\WeekStart;
use App\Support\BlindIndex;
use App\ValueObjects\Formats;
use BackedEnum;
use Closure;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $email_index
 * @property Locale|null $locale
 * @property Theme|null $theme
 * @property NumberFormat|null $number_format
 * @property DateFormat|null $date_format
 * @property WeekStart|null $week_starts_on
 * @property TimeFormat|null $time_format
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property bool $is_instance_admin
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property int|null $current_household_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Household|null $currentHousehold
 * @property-read Collection<int, Household> $households
 * @property-read Collection<int, Member> $members
 */
#[Fillable(['name', 'email', 'password', 'locale', 'theme', 'number_format', 'date_format', 'week_starts_on', 'time_format', 'current_household_id'])]
#[Hidden(['email_index', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasHouseholds, Localizable, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * A reset link an Instance Admin made stops working when the User's password or email changes, however it changed.
     */
    protected static function booted(): void
    {
        static::updated(function (self $user) {
            if ($user->wasChanged('password') || $user->wasChanged('email_index')) {
                ResetLink::endPendingFor($user, ResetLinkStatus::Changed);
            }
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
            'name' => ProtectedAttribute::class.':platform',
            'email' => ProtectedAttribute::class.':platform,email_index',
            'email_verified_at' => 'datetime',
            'is_instance_admin' => 'boolean',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Find users whose email is exactly the given address, ignoring case.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWhereEmail(Builder $query, string $email): void
    {
        $query->where('email_index', BlindIndex::of($email));
    }

    /**
     * Whether the User has a second factor set up: confirmed two-factor authentication or a passkey.
     */
    public function hasSecondFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null || $this->hasPasskeysEnabled();
    }

    /**
     * Get the identifier stored in password reset tokens: the blind index, never the readable email.
     */
    public function getEmailForPasswordReset(): string
    {
        return $this->email_index;
    }

    /**
     * The language the user chose.
     *
     * A stored value the app is no longer available in reads as no choice, so it can never lock the user out.
     *
     * @return Attribute<Locale|null, Locale|string|null>
     */
    protected function locale(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : Locale::tryFrom($value),
            set: fn (Locale|string|null $value) => $value instanceof Locale ? $value->value : $value,
        );
    }

    /**
     * How the user wants the app to look. No choice reads as following their device.
     *
     * @return Attribute<Theme|null, Theme|string|null>
     */
    protected function theme(): Attribute
    {
        return $this->choice(Theme::class);
    }

    /**
     * How the user wants numbers written. No choice reads as their language's habit.
     *
     * @return Attribute<NumberFormat|null, NumberFormat|string|null>
     */
    protected function numberFormat(): Attribute
    {
        return $this->choice(NumberFormat::class);
    }

    /**
     * How the user wants dates written. No choice reads as their language's habit.
     *
     * @return Attribute<DateFormat|null, DateFormat|string|null>
     */
    protected function dateFormat(): Attribute
    {
        return $this->choice(DateFormat::class);
    }

    /**
     * The day the user's weeks start on. No choice reads as their language's habit.
     *
     * @return Attribute<WeekStart|null, WeekStart|string|null>
     */
    protected function weekStartsOn(): Attribute
    {
        return $this->choice(WeekStart::class);
    }

    /**
     * How the user wants the time of day written. No choice reads as their language's habit.
     *
     * @return Attribute<TimeFormat|null, TimeFormat|string|null>
     */
    protected function timeFormat(): Attribute
    {
        return $this->choice(TimeFormat::class);
    }

    /**
     * Read a stored choice as its enum, and write one back as its value.
     *
     * Like the language, a stored value the app no longer knows reads as no choice, so it can never lock the user out.
     *
     * @template TChoice of BackedEnum
     *
     * @param  class-string<TChoice>  $enum
     * @return Attribute<TChoice|null, TChoice|string|null>
     */
    private function choice(string $enum): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : $enum::tryFrom($value),
            set: fn (BackedEnum|string|null $value) => $value instanceof BackedEnum ? $value->value : $value,
        );
    }

    /**
     * Get how the user reads numbers, dates and times: their own choices, and their language's habits for the rest.
     */
    public function formats(): Formats
    {
        return Formats::forUser($this);
    }

    /**
     * Get the language to use for anything sent to the user, such as emails.
     *
     * Without a chosen language, whatever language is current is used.
     */
    public function preferredLocale(): ?string
    {
        return $this->locale?->value;
    }

    /**
     * Run the callback in the user's language, for anything made for them that is not a notification.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function inPreferredLocale(Closure $callback): mixed
    {
        return $this->withLocale($this->preferredLocale(), $callback);
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
