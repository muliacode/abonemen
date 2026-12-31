# A cancelled Trial stays a Trial until its free period ends

A Trial is a Subscription that is free until `trial_ends_on` (the day its first payment falls), has a `trial_cancel_by` date (the last day to cancel without being charged, never later than the end) and a `trial_converts` choice: it either starts billing at the end or just stops. The three columns are plain (ADR 0010), so the scheduled command needs no Household key, and they stay as a record once the Trial has moved on.

On `trial_ends_on`, on the Household's own day, `subscriptions:apply-lifecycle` moves the Trial (rows in the `AUTOMATIC` table of ADR 0012):

- starts billing: Active, its next payment date being the end date;
- just stops: Ended, remembering the end date as the day it ended;
- cancelled after its cancel-by date: Cancelled, keeping the "ends on" date it already has.

Cancelling a Trial by hand does not change its status, because a Cancelled Subscription counts as a cost until its "ends on" date and a Trial must never cost anything while it is free:

- **On or before the cancel-by date** it asks for no date. The Trial is set to just stop, so it ends on its end date with no cost at all.
- **After the cancel-by date** it asks for an "ends on" date, offered as one cycle after the free period ends (the first paid period) and editable because vendors differ. It must come after the free period. The Trial keeps its status and `ends_on` holds the date; on the end date it becomes Cancelled and counts as a cost until `ends_on`. Undo cancel clears the date again.
- A Trial that is set to just stop has nothing to cancel, so Cancel is not offered. Switching it back to "starts billing" is done when changing the Trial.

The cancel-by day itself is still in time ("the last day to cancel"), and the day is the Household's. A Trial moved to Cancelled or Ended in a catch-up run long after its dates passes through both moves in one run, because the Trial rows come first in `AUTOMATIC`.

The first price of a Trial starts on the day it is added, not on its end date, so a Price change recorded during the free period still applies to the first payment. `Subscription::firstPaidPrice()` answers what that payment is and `willConvert()` whether the Trial will start billing; the dashboard's "will convert" line (#18) reads them. `Subscription::cancelByDates()` lists the days by which the Subscription can still be cancelled without being charged, today only a Trial's cancel-by date; Commitments (#17) add their commitment end date there, and needs-action (#19) and Reminders (#20) read that one list.
