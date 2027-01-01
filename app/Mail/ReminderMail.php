<?php

namespace App\Mail;

use App\Data\NeedsActionItem;
use App\Enums\ReminderKind;
use App\Models\Household;
use App\Models\Subscription;
use App\ValueObjects\Formats;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A Reminder to one person about one event of one Subscription (ADR 0018).
 *
 * It says what it is about, the Subscription, the amount and the date, so that it can be acted on without opening the
 * app, and links to the Subscription's own page. It carries the name and the price, which is exactly what the email
 * Disclosure says Reminders carry, and nothing else of the Household: no notes, no address of the service, no names of
 * people. It has no images, no tracking and no link that leaves the app.
 *
 * It is written when it is sent, in the recipient's language, and only after the Household's email Connection has
 * allowed it (HouseholdMail). It holds the Subscription itself, never a copy of its words, so that nothing readable
 * waits anywhere in between.
 */
class ReminderMail extends HouseholdMail
{
    public function __construct(
        Household $household,
        public readonly Subscription $subscription,
        public readonly ReminderKind $kind,
        public readonly CarbonImmutable $date,
        public readonly CarbonImmutable $today,
        public readonly ?Formats $formats = null,
    ) {
        parent::__construct($household);
    }

    public function envelope(): Envelope
    {
        $name = $this->subscription->name;
        $date = $this->longDate();

        return new Envelope(subject: match ($this->kind) {
            ReminderKind::Payment => __(':name: payment on :date', ['name' => $name, 'date' => $date]),
            ReminderKind::RenewBy => __(':name: renew by :date', ['name' => $name, 'date' => $date]),
            ReminderKind::TrialCancelBy, ReminderKind::CommitmentCancelBy => __(':name: cancel by :date', ['name' => $name, 'date' => $date]),
            ReminderKind::TrialEnds => __(':name: free trial ends on :date', ['name' => $name, 'date' => $date]),
            ReminderKind::Resumes => __(':name: starts again on :date', ['name' => $name, 'date' => $date]),
            ReminderKind::PaymentOverdue => __(':name: did the payment of :date go through?', ['name' => $name, 'date' => $date]),
            ReminderKind::PaymentOverdueAgain => __(':name: the payment of :date is still not confirmed', ['name' => $name, 'date' => $date]),
        });
    }

    public function content(): Content
    {
        $amount = $this->amount();

        // Public properties of a mailable are view data too and win over the same name here, so none of these is called
        // `date`, `kind`, `subscription` or `today`.

        return new Content(html: 'mail.reminder', text: 'mail.reminder-text', with: [
            'reason' => $this->reason(),
            'name' => $this->subscription->name,
            'amount' => $amount?->format($this->readAs()),
            'dateLabel' => $this->dateLabel(),
            'dateText' => $this->longDate(),
            'url' => route('subscriptions.show', ['current_household' => $this->household->ulid, 'subscription' => $this->subscription->getKey()]),
        ]);
    }

    /**
     * Say what is going on and what to do, in plain words.
     */
    private function reason(): string
    {
        if ($this->kind === ReminderKind::PaymentOverdueAgain) {
            return __('Payment of :amount for :name, due on :date, is still not confirmed. Did it go through?', [
                'amount' => $this->subscription->priceOn($this->date)->format($this->readAs()),
                'name' => $this->subscription->name,
                'date' => $this->longDate(),
            ]);
        }

        $needsAction = $this->kind->needsActionKind();

        return $needsAction === null
            ? __('A payment is coming up on :date.', ['date' => $this->longDate()])
            : (new NeedsActionItem($needsAction, $this->subscription, $this->date, $this->today, formats: $this->readAs()))->reason();
    }

    /**
     * Get what the event costs: the price valid on the day, or what the first payment after a free period will be.
     * Nothing when nothing will be charged, such as a free trial that stops by itself.
     */
    private function amount(): ?Money
    {
        return match ($this->kind) {
            ReminderKind::TrialCancelBy, ReminderKind::TrialEnds => $this->subscription->firstPaidPrice(),
            default => $this->subscription->priceOn($this->date),
        };
    }

    private function dateLabel(): string
    {
        return match ($this->kind) {
            ReminderKind::Payment => __('Payment on'),
            ReminderKind::RenewBy => __('Renew by'),
            ReminderKind::TrialCancelBy, ReminderKind::CommitmentCancelBy => __('Cancel by'),
            ReminderKind::TrialEnds => __('Free trial ends'),
            ReminderKind::Resumes => __('Starts again'),
            ReminderKind::PaymentOverdue, ReminderKind::PaymentOverdueAgain => __('Due on'),
        };
    }

    /**
     * The date with its year, because an email is read later and elsewhere than a screen.
     */
    private function longDate(): string
    {
        return $this->readAs()->date($this->date);
    }

    /**
     * How the recipient reads numbers and dates: the formats they were sent with, or else their language's habits.
     * The language is the one in effect, which is the recipient's while the message is being written.
     */
    private function readAs(): Formats
    {
        return $this->formats ?? Formats::automatic(app()->getLocale());
    }
}
