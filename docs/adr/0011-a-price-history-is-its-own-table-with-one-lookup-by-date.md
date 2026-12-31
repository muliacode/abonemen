# A Subscription's price history is its own table, read through one lookup by date

A Subscription's prices live in `subscription_prices`: one row per price, with the day it starts (`effective_from`), the price (stored protected, ADR 0005) and the currency (plain, like every currency code). The first row is the price the Subscription was added with, dated the day its cycle began; every row after it is a Price change. A Subscription has at most one row per day, so recording a second change for the same day replaces the first, which is also how a mistake is corrected.

Everything that needs a price by date asks one module, `PriceHistory::on($date)` (reached as `Subscription::priceOn($date)`, with the Subscription's `prices` loaded). A price applies from its day on, the day itself included, until the next one starts. A date before the first row takes the first price, so a change dated before the first payment simply makes the earlier price the first. Totals, the Monthly equivalent, Budgets and exports must go through it and never pick rows by hand, so that they all follow the price valid at the time and a currency switch is never missed.

The Subscription keeps `price_minor` and `currency` as a copy of the price valid today, so that code that only wants "the price now" (and everything written before price history existed) keeps working. The history is the truth and the copy follows it:

- recording a Price change that is already valid today copies it at once (`RecordPriceChange`);
- a change dated in the future is picked up on its day by `subscriptions:sync-prices`, scheduled hourly like `subscriptions:advance-dates`, judging "today" on each Household's own calendar day. It only looks at Subscriptions that have more than one row and it is idempotent, so running it twice, or late, changes nothing more;
- the price typed on the edit form corrects the price valid today (a typo is not a Price change) and leaves later changes alone.

Screens that show a price (the list and the Subscription page) read it from the history for today rather than from the copy, so they are right the moment a day starts, even before the hourly command has run.

Why not derive the price everywhere and drop the copy: the copy is one protected column the existing code already reads, and it lets the platform keep it right without a page ever being opened. Why not a scheduled job that rewrites the Subscription only: then a screen would be wrong for up to an hour after midnight, and a total for a past date could not be answered at all.

What this means for later work:

- A Paid Payment in Recorded mode stores its own actual amount and is never rewritten by a Price change; only the scheduled price follows the history.
- To add up money over time, load the Household's Subscriptions with `prices` and call `priceOn()` per payment date, grouped by currency (ADR 0010).
- An export includes `$subscription->prices` (date, price, currency) as the price history.

Known and accepted: the first row is dated the day the cycle began when the Subscription was added. Changing the next payment date later does not move it, because a date before the first row already takes the first price, so no total changes. The price and currency typed on the edit form correct the price valid today in place; they are for fixing a typo, and a real change of price or currency is a Price change.
