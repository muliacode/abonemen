# "Needs action" is one pure module that Reminders reuse

What a Household should act on is decided in one place, `NeedsAction::items(subscriptions, today, leadDays)`, which reads nothing from the database and returns ordered `NeedsActionItem`s: a kind, the Subscription, the date and a reason in plain words. The dashboard block asks it through `forUser()`, which loads only what `Subscription::readableBy()` allows (ADR 0002, ADR 0013), so Visibility narrows the list when it arrives with no change here. Reminders (#20) ask the same question to know who to tell and when; they never keep a list of their own.

Decisions that are easy to undo and so worth writing down:

- **One item per Subscription**, so the list stays short. A cancel-by deadline in reach wins, because missing it costs money and an overdue "renew by" date would otherwise hide it; with none, the date that falls first. Ties on a day go to the kind that costs money if missed (`NeedsActionKind::rank()`).
- **Dates come from the Subscription, not from this module.** Cancel-by dates (a Trial's, a Commitment's) are `Subscription::cancelByDates()`; the Trial, Paused, Cancelled and "renew by" dates are plain columns. Nothing here computes a payment or a price.
- **Only a "renew by" date can be overdue.** Every other date moves by itself on its day (ADR 0012), so a past one is not listed. A Cancelled Subscription is listed only before its "ends on" day, because on that day it is Ended and can no longer be undone.
- **A Trial's last day is listed only when nothing is left to cancel for free.** Before that the cancel-by item says when the trial ends and when to cancel by.
- **The lead time is `Household::reminderLeadDays()`**, the platform default of 3 days from `config('abonemen.reminder_lead_days')`. The Owner's own choice (#20) replaces that one method body with a column; the list and Reminders both read it.
- **Reasons are built when asked, not stored**, so the same item reads in the language of whoever it is shown or sent to.
- **When there is nothing to do the block is not there**, rather than saying so: the calmer screen.
