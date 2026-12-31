# A Commitment keeps its dates plain and its fee protected, and the fee is never a cost

A Subscription's Commitment (a minimum term, as people read it on the screen) is three columns on `subscriptions`:

- `commitment_ends_on`: the commitment end date. Plain, like every date (ADR 0005, ADR 0010).
- `commitment_renewal_months`: for how many months it rolls over once it ends, or null. Plain, as the cycle is.
- `commitment_fee`: the early-cancellation fee, as one protected JSON value (ADR 0005): `none`, a `fixed` amount with its currency, or a `share` of the remaining payments in hundredths of a percent. A fee of none is stored as nothing.

The end date and the renewal length stay plain because the platform needs them to operate without a Household key: `subscriptions:roll-commitments` (hourly, on each Household's own calendar day, idempotent) moves a Commitment with a renewal length on, the day after its end date, to the first end date that is today or later, counted in renewal lengths from the stored one, so its last day stays the cancel-by date; and the cancel-by lists and Reminders compare dates. What the fee is, which is what the Commitment costs a person, is protected. A raw database dump shows when a term ends, never what leaving it costs.

**The fee is information and never a cost.** It is worked out on demand by `Subscription::expectedEarlyCancellationFee($endsOn)` and shown by `SubscriptionLifecycle::warnings()` in the cancel dialog; nothing that adds up money (prices, the Monthly equivalent, Due this month, Budgets, statistics) reads it, and `CommitmentsTest` fails if another class starts calling that method. It is never a Payment and never rewrites one.

How the expected fee is worked out, in `Commitment::expectedFee()`:

- Ending on the commitment end date or later is outside the Commitment and costs nothing: the payment dated that day starts the next term.
- Otherwise the remaining payments are those dated from the "ends on" date up to, not including, the commitment end date, counted on the Subscription's Cycle from its cycle start. A fixed fee is due whatever remains; a share is taken of their sum.
- Each remaining payment is priced on its own date with `Subscription::priceOn()` (ADR 0011), so a Price change inside the Commitment is followed.
- A share cannot be added up over payments in more than one currency, so then the amount is unknown, and the dialog says so in words without naming an amount. A fixed fee keeps the currency it was given.

When the fee is every remaining payment (a share of 100), the cancel dialog starts on the commitment end date, the one day that costs nothing.

**The commitment end date is a cancel-by date.** `Subscription::cancelByDates($today)` returns the dates, by name, by which a Subscription must be cancelled to avoid the next period: today or later, and only while it can still be cancelled (Trial, Active or Paused). The needs-action list and Reminders ask it and take the earliest; a Trial's own cancel-by date (#15) is a second entry in it.

Known and accepted: a rolled end date is counted from the stored one, not from the date first typed, so a term that ends on the 31st and renews monthly stays on the 28th after February. A Commitment without a renewal length is left alone when it ends, so it simply lapses and costs nothing to leave.
