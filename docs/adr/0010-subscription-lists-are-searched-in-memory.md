# Protected Subscription fields are searched, sorted and filtered in memory

A Subscription's name, notes, web address and price are stored protected (ADR 0005), so the database holds only ciphertext and cannot search, sort or sum them. The Subscription list therefore loads the Subscriptions a person may read in one Household, decrypts them in the application and searches, sorts and filters them there. Only the plain columns (status, Category, Holder, Payment method, the Household itself) narrow the query first.

Why not a blind index per word or a searchable-encryption scheme: it would leak which Subscriptions share a word, would need every field indexed again whenever a word changes, and adds a second secret to guard, for a list that is a few dozen rows per Household. Decrypting a Household's rows takes one Household key and a few milliseconds.

What this means for later work:

- A search term is never sent to the database. A test records the queries and fails if it appears in one.
- Anything that adds up money (totals, the Monthly equivalent, Budgets) also works on the loaded rows, grouped by currency.
- The list is not paginated while Households are this small. If one grows large enough to matter, page the plain-column query first and search only what that returns, or cache the decrypted names per request. Do not move a protected value into a plain column to make it searchable.

The date a Subscription's cycle counts from (`cycle_start_date`) is plain, like every date, because the platform has to advance `next_payment_date` without a Household key: the scheduled `subscriptions:advance-dates` command reads only dates, cycles and statuses.
