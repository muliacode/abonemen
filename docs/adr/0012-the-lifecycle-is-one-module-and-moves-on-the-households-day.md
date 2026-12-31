# The lifecycle is one module, and dated moves happen on the Household's day

Moving a Subscription between Trial, Active, Paused, Cancelled and Ended is decided in one place, `App\Support\SubscriptionLifecycle`. It holds the table of allowed moves, what each move asks for (a resume date for Pause, an "ends on" date for Cancel) and changes, and the moves that happen by themselves when a date comes. Screens, the scheduled command and later tickets ask it; none of them re-state a rule. A move is checked again, under a lock, against what is stored at that moment, so a stale page cannot make a move that is no longer allowed, and a refusal is a plain-language `LifecycleException`.

The moves that happen by themselves (a Paused Subscription returns to Active on its resume date, a Cancelled one becomes Ended on its "ends on" date) run in `subscriptions:apply-lifecycle`, hourly, with the Household's own calendar day as "today" like `subscriptions:advance-dates`. The command only moves a Subscription from the status it still has, so it is idempotent and safe next to a person acting at the same moment. It reads plain columns only (ADR 0010), so it needs no Household key.

The dates mean: `resume_on` is the day a Paused Subscription becomes Active; `ends_on` is the day a Cancelled one becomes Ended, and afterwards the day it ended. A Cancelled Subscription counts as a cost while today is before `ends_on`, and the cancellation can be undone only until then. A date given by a person must be after today; stopping today is "Mark as ended".

Where later work plugs in, so that none of it needs a second copy of the rules:

- Trials (#15, ADR 0013) add their rules to `refusal()` and their automatic moves as rows in `AUTOMATIC`.
- Commitments (#17) add the expected early-cancellation fee as a line in `warnings()` for the Cancel action, which the dialog already shows; the fee is information and never enters a total.
- Actions are named by `LifecycleAction`; a new move is a case there plus a row in `MOVES`.

A Subscription's page asks `available()` for its buttons and authorises with `changeLifecycle`, which delegates to the `update` scope, so a role that manages only its own Subscriptions can move only those.
