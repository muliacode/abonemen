# The dashboard figures come from one module that takes a day

The Monthly equivalent, Due this month and the list of what is coming up are worked out in one place, `App\Support\SubscriptionTotals`. It takes the Subscriptions a person may read (with their prices loaded) and the Household's own calendar day, and returns the money per currency and the payments coming up. It never reads the clock, so any day can be asked about, and the dashboard page only loads Subscriptions and prints what comes back. The reports and Budgets that come later ask the same module instead of adding up again.

It reuses what already decides each part: `Subscription::countsAsCostOn` (Active, and Cancelled until its "ends on" date; never Paused, Ended or a Trial), `Subscription::priceOn` (the price and currency valid on the day the money is for) and `Cycle` (a year is 1/12 a month, 52/12 for weeks and 365/12 for days; payment dates counted from the day the cycle began).

Decisions that are not obvious from the code:

- **Money is never converted.** Each currency has its own figures. A currency that only appears through a Price change, such as one that switches the currency from a date this month, gets its own block with 0 where nothing counts yet.
- **Monthly equivalent is today's price; Due this month is the price on each payment day.** The first is "what the household pays per month now", the second is cash, so a Price change that starts on the 20th is in the month's figure only for payments on or after the 20th.
- **Due this month is the whole calendar month**, payments already made included, as the cash view of the month. It is projected from the cycle, like every figure until Recorded mode exists (ADR 0004).
- **A Cancelled Subscription is charged only on days before its "ends on" date**, the first day it no longer counts.
- **A Subscription that is renewed by hand has one date**, the "renew by" date, in Due this month and Coming up. A date that has passed is not "coming up"; the needs-action list deals with it.
- **Coming up is one row per Subscription**, its next payment in the next 30 days counting today, soonest first. A weekly Subscription is one row, not four, so the list stays calm; the month's cash is in Due this month.
- **Status is the one stored now.** A Paused Subscription is not charged later this month even if it resumes then, and a Trial that converts this month is not in Due this month; both are told elsewhere (its page, the trial line). Only a Cancelled Subscription is judged by a date, its "ends on" day.
- **Trials are not in the totals.** The "will start billing" line lists the Trials set to convert with the price they will first pay; it is information, never added to a total.
