<?php

namespace App\Data;

use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\Tag;
use App\ValueObjects\Formats;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * A Subscription as the list and its page show it: plain words and readable amounts, ready to print.
 *
 * Building one reads the protected fields, so it is only made for the Subscriptions a person may see. Its price is the one
 * valid today, from the price history, so the Subscription's prices must be loaded with it.
 */
readonly class SubscriptionRow
{
    /**
     * @param  list<string>  $tags  The names of its Tags, by name; empty when they were not loaded
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $price,
        public string $cycle,
        public string $nextDateLabel,
        public string $nextDate,
        public string $dateSortKey,
        public bool $dateHasPassed,
        public string $holder,
        public int $holderId,
        public string $category,
        public int $categoryId,
        public ?string $paymentMethod,
        public ?int $paymentMethodId,
        public SubscriptionStatus $status,
        public bool $renewsAutomatically,
        public ?string $notes,
        public ?string $url,
        public bool $showsNextDate = true,
        public ?string $statusNote = null,
        public ?string $commitmentTerm = null,
        public ?string $commitmentFee = null,
        public array $tags = [],
        public ?int $logoVersion = null,
    ) {
        //
    }

    /**
     * Read a Subscription whose Holder, Category and Payment method are loaded, and its Tags if they are to be shown.
     */
    public static function of(Subscription $subscription, Household $household, ?Formats $formats = null): self
    {
        $formats ??= Formats::current();
        $today = CarbonImmutable::now($household->timezone)->format('Y-m-d');
        $date = $subscription->next_payment_date;

        return new self(
            id: $subscription->id,
            name: $subscription->name,
            price: $subscription->priceOn(new DateTimeImmutable($today))->format($formats),
            cycle: $subscription->cycle()->label(),
            nextDateLabel: match (true) {
                $subscription->status === SubscriptionStatus::Trial => __('First payment'),
                $subscription->renews_automatically => __('Next payment'),
                default => __('Renew by'),
            },
            nextDate: $formats->date($date),
            dateSortKey: $date->format('Y-m-d'),
            dateHasPassed: $date->format('Y-m-d') < $today,
            holder: $subscription->holder->label(),
            holderId: $subscription->holder_id,
            category: $subscription->category->name,
            categoryId: $subscription->category_id,
            paymentMethod: $subscription->paymentMethod?->name,
            paymentMethodId: $subscription->payment_method_id,
            status: $subscription->status,
            renewsAutomatically: $subscription->renews_automatically,
            notes: $subscription->notes,
            url: $subscription->url,
            showsNextDate: $subscription->status === SubscriptionStatus::Active || ($subscription->status === SubscriptionStatus::Trial && (! $subscription->hasTrialTerms() || $subscription->trial_converts)),
            statusNote: self::statusNote($subscription, CarbonImmutable::parse($today, $household->timezone), $formats),
            commitmentTerm: self::commitmentTerm($subscription, $today, $formats),
            commitmentFee: self::commitmentFee($subscription, $formats),
            tags: self::tags($subscription),
            logoVersion: self::logoVersion($subscription),
        );
    }

    /**
     * The address of the logo, or null when there is none. It changes with the picture, so that a browser that kept the old
     * one asks again.
     */
    public function logoUrl(Household $household): ?string
    {
        return $this->logoVersion === null
            ? null
            : route('subscriptions.logo.show', ['current_household' => $household->ulid, 'subscription' => $this->id, 'v' => $this->logoVersion], false);
    }

    /**
     * When the logo last changed, when the Subscription was read with it: query with withMax('logo as logo_updated_at', 'updated_at').
     */
    private static function logoVersion(Subscription $subscription): ?int
    {
        $changed = $subscription->getAttribute('logo_updated_at');

        return $changed === null ? null : (int) strtotime((string) $changed);
    }

    /**
     * Get the names of its Tags, in alphabetical order, when they are loaded.
     *
     * @return list<string>
     */
    private static function tags(Subscription $subscription): array
    {
        if (! $subscription->relationLoaded('tags')) {
            return [];
        }

        return array_values($subscription->tags->map(fn (Tag $tag) => $tag->name)->sortBy(fn (string $name) => mb_strtolower($name))->all());
    }

    /**
     * Say how long the minimum term runs, when there is one: "Until 1 June 2027. Renews for 12 months."
     */
    private static function commitmentTerm(Subscription $subscription, string $today, Formats $formats): ?string
    {
        $commitment = $subscription->commitment();

        if ($commitment === null) {
            return null;
        }

        $end = $formats->date($commitment->endsOn);

        $term = $commitment->endsOn->format('Y-m-d') < $today
            ? __('Ended on :date.', ['date' => $end])
            : __('Until :date.', ['date' => $end]);

        return $commitment->renewalMonths === null
            ? $term
            : $term.' '.trans_choice('Renews for :count month.|Renews for :count months.', $commitment->renewalMonths);
    }

    /**
     * Say what cancelling inside the minimum term costs, in the plain words it was given in. It is information only and is
     * never added to a total.
     */
    private static function commitmentFee(Subscription $subscription, Formats $formats): ?string
    {
        $fee = $subscription->commitment()?->fee;

        if ($fee === null) {
            return null;
        }

        return match ($fee->kind()) {
            'fixed' => $fee->fixedAmount()->format($formats),
            'share' => __(':percent% of the remaining payments', ['percent' => $fee->percent()]),
            default => __('None'),
        };
    }

    /**
     * Say in a sentence what the status means for this Subscription, when it has dates to tell. Active has none.
     */
    private static function statusNote(Subscription $subscription, CarbonImmutable $today, Formats $formats): ?string
    {
        if ($subscription->hasTrialTerms()) {
            return self::trialNote($subscription, $today, $formats);
        }

        if (! in_array($subscription->status, [SubscriptionStatus::Paused, SubscriptionStatus::Cancelled, SubscriptionStatus::Ended], true)) {
            return null;
        }

        $resumeOn = $subscription->resume_on;
        $endsOn = $subscription->ends_on;

        return match ($subscription->status) {
            SubscriptionStatus::Paused => $resumeOn ? __('It starts again on :date.', ['date' => $formats->date($resumeOn)]) : SubscriptionStatus::Paused->label(),
            SubscriptionStatus::Cancelled => $endsOn ? __('It still counts as a cost until :date.', ['date' => $formats->date($endsOn)]) : SubscriptionStatus::Cancelled->label(),
            default => $endsOn ? __('It ended on :date.', ['date' => $formats->date($endsOn)]) : SubscriptionStatus::Ended->label(),
        };
    }

    /**
     * Say in words how long a Trial is free and what happens next, so that the last day to cancel is never a surprise.
     */
    private static function trialNote(Subscription $subscription, CarbonImmutable $today, Formats $formats): string
    {
        $end = self::dayInWords($subscription->trial_ends_on, $today, $formats);
        $free = __('Free until :date.', ['date' => $end]);

        if (! $subscription->trial_converts) {
            return $free.' '.__('Then it stops and you will not be charged.');
        }

        if ($subscription->ends_on !== null) {
            return $free.' '.__('You cancelled it after the cancel-by day, so it ends on :date and you still pay for the first period.', ['date' => $formats->date($subscription->ends_on)]);
        }

        $afterwards = __('After that it costs :price :cycle.', ['price' => $subscription->firstPaidPrice()?->format($formats), 'cycle' => $subscription->cycle()->label()]);

        if ($subscription->trial_cancel_by !== null && $subscription->trial_cancel_by->format('Y-m-d') < $today->format('Y-m-d')) {
            return $free.' '.__('The last day to cancel for free has passed, so you will be charged then.').' '.$afterwards;
        }

        return $free.' '.__('Cancel by :date to avoid being charged.', ['date' => self::dayInWords($subscription->trial_cancel_by ?? $subscription->trial_ends_on, $today, $formats)]).' '.$afterwards;
    }

    /**
     * Name the day: "today", "tomorrow" or the date.
     */
    private static function dayInWords(CarbonImmutable $day, CarbonImmutable $today, Formats $formats): string
    {
        return match ($day->format('Y-m-d')) {
            $today->format('Y-m-d') => __('today'),
            $today->addDay()->format('Y-m-d') => __('tomorrow'),
            default => $formats->date($day),
        };
    }
}
