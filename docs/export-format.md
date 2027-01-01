# Export format

Abonemen can export a Household as **JSON** (one file) and as **CSV** (a ZIP file with one CSV file per list). Both use
open formats, hold the same data and are described here. The page is **Household > Export**.

Exports are for other programs, so they are the same for everyone: dates are ISO (`2027-01-31`), amounts are plain
decimals with a point (`1234.56`) and times are UTC. A User's language, number format and date format never change a file.

The format has a version. It is `1`. A change that could break a program reading the older files, such as removing or
renaming a column, raises it; adding a column or a list does not, so a reader must ignore what it does not know.

## What goes in

- Every User gets **what I can see**: the Subscriptions the User may read, and the Household's Categories, Payment
  methods, Tags and Members, which every Member sees, which Tags each exported Subscription carries, and the Budgets the
  User may see (Owners and Editors all of them, anyone else only the Budget of their own Member).
- An Owner can instead choose **Whole Household**: everything in the Household, including anything hidden from other
  Members. An Owner sees every Subscription, because Visibility hides only from Viewers and Contributors, so today the
  two hold the same. A Viewer or a Contributor never gets a Subscription hidden from them, in any export.
- Commitments (the minimum term of a Subscription and its early-cancellation fee) are in their own list, `commitments`.
- Nothing from another Household. Nothing about a User behind a Member (no email address, no password). Nothing
  stored on the platform for its operation.
- Protected values (names, notes, URLs, prices) are decrypted for the User who asks, at the moment they ask, and
  written only into their download. The response is never cached, and the file name holds no protected data.

The Instance Admin has no export of a Household they do not belong to.

## Lists

| List (JSON key, CSV file) | One row per |
| --- | --- |
| `subscriptions` | Subscription the requester may read |
| `price_history` | Price a Subscription has had, from its first price on |
| `commitments` | Subscription the requester may read that has a Commitment |
| `payments` | Payment stored for a Subscription the requester may read (Recorded mode) |
| `categories` | Category of the Household |
| `payment_methods` | Payment method of the Household |
| `tags` | Tag of the Household |
| `subscription_tags` | Tag on a Subscription the requester may read |
| `members` | Member of the Household |
| `budgets` | Budget the requester may see |

Each list is a table: the same columns in the same order in JSON and CSV. A text column that has no value is `null` in
JSON and an empty cell in CSV.

### `subscriptions`

| Column | Type | Meaning |
| --- | --- | --- |
| `id` | integer | The Subscription's id in this export. Other lists refer to it. |
| `name` | text | |
| `notes` | text or null | |
| `url` | text or null | The web address the User typed. |
| `price` | text | The price of one payment as a plain decimal with the currency's own number of places: `12.99`, `1500` (yen), `1.234` (Kuwaiti dinar). Never localised. |
| `price_minor` | integer | The same price in the currency's smallest unit (`1299`). |
| `currency` | text | ISO 4217 code, such as `EUR`. |
| `cycle_count`, `cycle_unit` | integer, text | How often it is paid: every `cycle_count` days, weeks, months or years (`day`, `week`, `month`, `year`). |
| `cycle_start_date` | date | The date the current cycle counts from. |
| `next_payment_date` | date | The next payment date, or the "renew by" date when it does not renew automatically. |
| `renews_automatically` | boolean | |
| `status` | text | `trial`, `active`, `paused`, `cancelled` or `ended`. |
| `resume_on` | date or null | While Paused, the day it returns to Active. |
| `ends_on` | date or null | While Cancelled, the day it becomes Ended; once Ended, the day it ended. |
| `holder_id`, `holder` | integer, text | The Member who holds it, and how that Member is shown (nickname, otherwise name). |
| `category_id`, `category` | integer, text | Its Category. |
| `payment_method_id`, `payment_method` | integer or null, text or null | The Payment method it is paid with, if any. |
| `has_logo` | boolean | Whether the Subscription has a logo. Only that: the picture is protected data and is not in the export, in either format. |
| `created_at`, `updated_at` | timestamp | When it was added and last changed. |

### `price_history`

One row per price a Subscription has had: its first price and each Price change after it. Only the price history of the Subscriptions in the export is there.

| Column | Type | Meaning |
| --- | --- | --- |
| `id` | integer | |
| `subscription_id` | integer | The Subscription (`subscriptions.id`). |
| `effective_from` | date | The day the price starts to apply. |
| `price`, `price_minor`, `currency` | text, integer, text | As in `subscriptions`. |

### `commitments`

One row per exported Subscription that has a Commitment (a minimum term). A Subscription without one has no row. The fee is what
cancelling early is expected to cost: information only, never a payment, and not part of any amount in `subscriptions`.

| Column | Type | Meaning |
| --- | --- | --- |
| `subscription_id` | integer | The Subscription (`subscriptions.id`). |
| `ends_on` | date | The commitment end date. Cancelling on that day, or later, costs no fee. |
| `renewal_months` | integer or null | For how many months it rolls over by itself when it ends; null when it does not. |
| `fee_kind` | text | `none`, `fixed` (a fixed amount) or `share` (a share of the payments remaining in the Commitment). |
| `fee_amount`, `fee_amount_minor`, `fee_currency` | text, integer, text | For `fixed` only, written like a price (`45.00`, `4500`, `EUR`); otherwise null. |
| `fee_percent` | text or null | For `share` only: the percentage as typed, such as `50` or `12.5`; otherwise null. |

### `payments`

One row per stored Payment of an exported Subscription. A Household that has never been in Recorded mode has none, and one that
went back to Projected keeps the ones it has. Only a Paid Payment has an amount, and it is the amount that was really paid: a
later Price change never alters it.

| Column | Type | Meaning |
| --- | --- | --- |
| `id` | integer | |
| `subscription_id` | integer | The Subscription (`subscriptions.id`). |
| `due_on` | date | The day the charge falls on. |
| `status` | text | `due` (not confirmed yet), `paid` or `skipped`. |
| `amount`, `amount_minor`, `currency` | text, integer, text | For `paid` only, written like a price (`10.89`, `1089`, `EUR`); otherwise null. |
| `settled_at` | timestamp or null | When it was marked as Paid or Skipped; null while Due. |
| `rate`, `rate_currency`, `rate_date` | text, text, date, or null | For `paid` only, and only when exchange rates were on when it was confirmed: the rate it was converted at (`1.0585`, units of `rate_currency` for one unit of `currency`), the Household's main currency of that day, and the day the rate was published. Null otherwise. |

### `categories`

`id`, `name`, `is_fallback` (boolean: the Category that Subscriptions without one fall back to).

### `payment_methods`

`id`, `name`. Only the label the User typed.

### `tags`

`id`, `name`. Only the name the User typed. Every Tag of the Household is here, including one no exported Subscription carries.

### `subscription_tags`

One row for each Tag a Subscription carries, so a Subscription with three Tags has three rows. Only the Tags of the Subscriptions in the export are here, so a Tag
on a Subscription hidden from the requester is not.

| Column | Type | Meaning |
| --- | --- | --- |
| `subscription_id` | integer | The Subscription (`subscriptions.id`). |
| `tag_id` | integer | Its Tag (`tags.id`). |

### `members`

`id`, `name`, `nickname` (text or null), `role` (`owner`, `editor` or `viewer`, or null for a Member nobody signs in as).

### `budgets`

A monthly Budget, for the whole Household, one Category or one Member. Only the Budgets the requester may see: an Owner or an Editor gets all of them, anyone
else only the Budget set for their own Member, and a Viewer or Contributor with none gets an empty list. A Household has at most one Budget for each of these.

| Column | Type | Meaning |
| --- | --- | --- |
| `id` | integer | The Budget's id in this export. |
| `scope` | text | `household`, `category` or `member`. |
| `category_id` | integer or null | For `category`: the Category (`categories.id`). |
| `member_id` | integer or null | For `member`: the Member (`members.id`), whose Subscriptions it counts. |
| `amount`, `amount_minor`, `currency` | text, integer, text | The monthly amount, written like a price (`100.00`, `10000`, `EUR`). The currency is always the Household's main currency. |

## Types

- **Dates** are `YYYY-MM-DD`. **Timestamps** are ISO 8601 in UTC, `2026-12-31T09:30:00Z`.
- **Booleans** are `true` and `false` in both formats.
- **Integers** are plain digits, in JSON as numbers.
- **Text** is UTF-8.

## JSON

One JSON document ([RFC 8259](https://www.rfc-editor.org/rfc/rfc8259)), UTF-8, with one record per line so that it is
readable and a tool can read it by line.

```json
{
  "format": "abonemen-export",
  "version": 1,
  "exported_at": "2026-12-31T09:30:00Z",
  "scope": "visible",
  "household": {"id": "01JGX...", "name": "The Smiths", "main_currency": "EUR", "timezone": "Europe/Amsterdam"},
  "subscriptions": [
    {"id": 7, "name": "Netflix", "price": "12.99", "price_minor": 1299, "currency": "EUR", "...": "..."}
  ],
  "price_history": [],
  "commitments": [],
  "payments": [],
  "categories": [],
  "payment_methods": [],
  "tags": [],
  "subscription_tags": [],
  "members": [],
  "budgets": []
}
```

- `format` is always `abonemen-export`; check it, then `version`.
- `scope` is `visible` (what I can see) or `household` (whole Household).
- `household.id` is the Household's ID, the one in its file name.
- JSON is data, so text is written exactly as it was typed.

## CSV

A ZIP file with `subscriptions.csv`, `price_history.csv`, `commitments.csv`, `payments.csv`, `categories.csv`, `payment_methods.csv`, `tags.csv`, `subscription_tags.csv`, `members.csv` and `budgets.csv`, following
[RFC 4180](https://www.rfc-editor.org/rfc/rfc4180). The ZIP's comment is `abonemen-export version 1`. It is one file per
list because a spreadsheet holds one table.

- The first line is the column names. Commas separate cells, lines end in CRLF, and a cell with a comma, a double quote
  or a line break is wrapped in double quotes, with a quote inside doubled.
- **UTF-8 with no byte order mark**, always. Some spreadsheets guess the wrong encoding when they open a file by
  double-clicking it; import it instead (in Excel: Data > From Text/CSV, File origin: UTF-8; in LibreOffice the import
  dialog's Character set: UTF-8). A byte order mark would make the files start with three invisible bytes that other
  programs read as part of the first column name.
- **Formulas are neutralised.** A text cell that begins with `=`, `+`, `-`, `@`, a tab or a carriage return is written
  with a single quote in front of it (`'=1+1`), so that a spreadsheet shows it as text instead of running it. This
  follows OWASP's advice for CSV injection. It changes the text in the file: remove a leading `'` when reading it back. Numbers
  and booleans are never text, so they are left alone.

## File names

`abonemen-<household id>-<date>.json` and `.zip`, and `abonemen-<household id>-whole-<date>.json` and `.zip` for a
whole-Household export. The date is the Household's own calendar day. No name, note or other typed text is in a file name.

## Adding a list (for developers)

A list is an `App\Export\ExportPart`: a name, its columns and its rows. Add the class to `ExportRegistry::PARTS` and
describe its columns here, and both formats and the page pick it up. A list that hangs off Subscriptions (a price history)
starts its rows from `ExportContext::subscriptions()`, which holds only the Subscriptions the requester may read, so it
follows Visibility with no change. A new column on Subscriptions is one line in `SubscriptionsPart::fields()`.
