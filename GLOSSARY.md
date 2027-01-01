# Abonemen

A privacy-first tracker that lets households see what recurring services they pay for, when, and why, without touching a bank account.

## Language

### People and access

**Household**:
The scope that owns all data. A platform can have zero, one or many Households; each has at least one Member.
_Avoid_: Team, family, account, tenant

**Member**:
A person within a Household that Subscriptions can be held by. A Member may or may not be linked to a User. A Member is shown by its Nickname when it has one, otherwise by its name, and that label is unique within the Household. Two Members with the same name are told apart by a Nickname; names themselves need not be unique.
_Avoid_: Person, profile, family member

**Nickname**:
An optional label a Member is shown by instead of its name, so that two Members with the same name can be told apart. It must not match any other Member's label in the Household, whether that is their name or their Nickname.
_Avoid_: Alias, display name

**User**:
A sign-in identity. A User can belong to several Households, and belongs to a Household only through exactly one Member in it.
_Avoid_: Account, login

**Instance Admin**:
A User who operates the platform (platform configuration and administration), separate from any Household role. Never sees a Household's financial information unless they are a Member of that Household. An instance always has at least one, and an Instance Admin enters their section only with a second factor. An Instance Admin can also require a second factor (two-factor authentication or a passkey) of every User; whoever has none is sent to set one up before reaching anything else. (ADR 0028) On the public password pages, where a visitor cannot be expected to know the term, they are called "the instance operator".
_Avoid_: Super admin, root

**Platform health**:
The Instance Admin's page of platform-wide totals: Households, Users, Subscriptions, database size, logo size and failed jobs. Only totals: no name or count of what is inside a Household. Where a total could stand for one Household it is a range, and sizes are rounded. The Households list carries the only per-Household facts: name, creation date, user count and a coarse storage size, never a count of Subscriptions or Members. (ADR 0027)
_Avoid_: Statistics, analytics (nothing is measured about people)

**Role**:
A named set of Permissions that a User holds in a Household. Owner, Editor, Contributor and Viewer are the default roles; Households may add custom roles after 1.0.
_Avoid_: Level, type

**Permission**:
A single ability within a Household, with a scope of all Subscriptions, only those the User holds, or only those visible to them. Example: cancel the Subscriptions you hold.

**Owner**:
The default role with full management rights over the Household and its data; it always carries every Permission and cannot be reduced. A Household always has at least one Owner, and may later display the role under a name of its choosing.
_Avoid_: Household admin, administrator

**Editor**:
The Household role that creates and edits all Subscriptions and other Household data, but does not manage the Household itself.

**Contributor**:
The Household role that creates and manages only the Subscriptions held by its own Member, and cannot reassign them. It reads what Visibility lets it, and always what it holds. Deleting what it holds is a Permission on the role that is off until an Owner switches it on for the Household ("Contributors may delete their own subscriptions"); each Household has its own Contributor role for that reason.

**Viewer**:
The Household role that can only read.

**Invite**:
How a User joins a Household: an Owner invites one email address, choosing the role and the Member it links to (an unlinked one or a new one). It is a single-use link that expires after 7 days and can be revoked. Only the person with that email address can accept it, and they cannot choose their own Member. It works even while registration is closed, for that address alone.

**Password reset mode**:
How a forgotten password is handled, chosen by the Instance Admin: by email (only while email reaches people) or by asking the instance operator, in which case the public page sends nothing and reveals nothing. (ADR 0025)

**Reset link**:
A single-use link an Instance Admin makes for a User, found by exact email, and hands over outside the app, whatever the password reset mode is. It lets its holder choose a new password, expires after an hour, is shown once, is replaced by a newer link, and stops when the User's password or email changes. Each making and use is logged without secrets. It signs nobody in and does not lower the second factor. (ADR 0025)

### Subscriptions

**Subscription**:
A recurring service, held by exactly one Member, paid on a cycle in a currency.
_Avoid_: Plan, contract, abonnement

**Holder**:
The Member in whose name a Subscription is held, and so the one responsible for managing or cancelling it.
_Avoid_: Subscriber, owner, account holder

**Visibility**:
Which Viewers and Contributors can see a Subscription: the Household's default (Visible to everyone, or Hidden from Viewers and Contributors), optionally overridden per Subscription as Household default, Visible to everyone or Restricted. Roles with the Permission to see Restricted Subscriptions (Owner and Editor by default) see everything, and a Holder always sees what they hold. A Subscription that is hidden from a person is not found by them at all: it is in no list, search, total, export or Reminder, and its address answers as an address that does not exist. Members, Categories, Tags and Payment methods are not hidden.

**Restricted**:
A Subscription's Visibility that lets only Owners, Editors and the Holder see it, plus any extra Users and whole roles (named, such as "Viewer") it was shared with. Because Editors hold the Permission to see Restricted Subscriptions, one cannot be hidden from an Editor; the person is made a Contributor instead.

**Cycle**:
How often a Subscription is paid: every N days, weeks, months or years. A monthly cycle that starts on the 31st falls on the last day of shorter months and returns to the 31st; a yearly one from 29 February falls on 28 February in common years.
_Avoid_: Frequency, interval, billing period

**Next payment date**:
The date of a Subscription's next payment. It moves on by itself once it has passed, on the Household's own calendar day, except when the Subscription does not renew automatically: then it is the "renew by" date and stays until a person acts on it.

**Subscription status**:
Where a Subscription is in its lifecycle: Trial, Active, Paused, Cancelled or Ended.

**Trial**:
A Subscription in a free period, with the day the free period ends, a cancel-by date and a choice of what happens then: it starts billing (becomes Active) or just stops (becomes Ended). It never counts as a cost while it is free. Cancelled on or before its cancel-by date it simply stops with its free period, at no cost. If it is cancelled after its cancel-by date, it becomes Cancelled at the trial's end, covering the first paid period; that "ends on" date is worked out from the cycle and can be edited.

**Paused**:
A Subscription temporarily stopped, producing no payments or costs, that returns to Active on a required resume date.

**Cancelled**:
A Subscription the User has cancelled whose paid period has not yet ended, until a required "ends on" date; it still counts as a cost until then. On the "ends on" date it becomes Ended by itself, so the date is the first day it no longer counts, and a cancellation can be undone only before that day.

**Ended**:
A Subscription that will never be charged again. Ended is final: coming back to the service means a new Subscription. It remembers the day it ended.

**Copy**:
The way to come back to an Ended Subscription: a new Subscription that takes over only the plain details (name, price, cycle, Category, Payment method, Holder, notes, web address) and starts clean, as Active, with its own dates and none of the old one's history.

**Cancel-by date**:
The last day to cancel a Trial or a Subscription without being charged for the next period. The day itself is still in time. A Commitment's end date is one. For a Trial it is never later than the day its free period ends and starts as that day.

**Commitment**:
An optional minimum term on a Subscription, running to a commitment end date and optionally rolling over by a renewal length in months. Cancelling before it ends may cost an Early-cancellation fee. Its end date counts as a Cancel-by date. On screen it is called "Minimum term".
_Avoid_: Contract

**Early-cancellation fee**:
What cancelling inside a Commitment is expected to cost: nothing, a fixed amount, or a percentage of the payments remaining in the Commitment. Shown as information when cancelling and never added to totals.

**Price change**:
A new price for a Subscription that takes effect from a given date, which may be in the future, and that may switch the currency. Earlier payments keep the old price; Paid Payments are never rewritten. Recording a second one for the same day replaces the first.

**Price history**:
Every price a Subscription has had: the price it was added with, then each Price change, each from its effective-from date. It answers what the price and currency are on any date, and totals follow it. The Subscription's current price is the one valid today.

**Category**:
The single group a Subscription belongs to, such as Streaming. A Household starts with a seeded set, named in its creator's language; from then on the names are the Household's own text and are never translated again. One of them, Uncategorised, is the fallback: a Subscription with no Category goes there, and deleting a Category moves its Subscriptions there. The fallback can be renamed but not deleted. An Owner or Editor adds, renames and deletes Categories.

**Tag**:
A free label that groups Subscriptions across Categories, such as "Family"; a Subscription can have any number (up to 50). Tags belong to the Household and everyone in it sees them. A name is unique in the Household ignoring case and surrounding spaces, so typing "family" picks the Tag "Family". They are made by typing them while adding or changing a Subscription, and an Owner or Editor renames and deletes them on the same page as Categories. Deleting a Tag only takes it off its Subscriptions. (ADR 0021)
_Avoid_: Label, keyword

**Payment method**:
A Household-level label typed by the user, such as "Visa ending 42", that a Subscription is paid with. It holds no real card or bank details, and something that looks like a card or account number is refused. Deleting one leaves its Subscriptions with no Payment method. An Owner or Editor adds, renames and deletes them.

**Logo**:
A small square picture that a Subscription shows in lists and on its page, so that the list is easy to scan. It is uploaded by someone who may edit the Subscription, or made from the icon of the Subscription's website. Either way it is re-drawn by the application (never kept as it arrived), stored protected, and shown only to people who may read the Subscription. A Subscription without one shows a tile with its initial. (ADR 0024)
_Avoid_: Avatar, thumbnail

### Payments and money

**Tracking mode**:
A per-Household choice of how payments are handled: Projected (payments are only calculated from the cycle, today's behaviour and the default) or Recorded (each payment is also stored and managed). Only an Owner chooses it. Switching to Recorded applies from the switch date forward only, with no backfill. Switching back to Projected keeps every stored Payment and makes no new ones; switching to Recorded again starts again from that day. The dashboard figures are calculated in both modes.

**Payment**:
A single charge of a Subscription. In Recorded mode it is stored with a status of Due, Paid or Skipped, and, once Paid, the actual amount, which starts as the scheduled price; in Projected mode it is only calculated.

**Due Payment**:
A stored Payment nobody has confirmed yet. One is made for each day a Subscription is charged, on that day in the Household's time zone, and it stays until someone marks it Paid or Skipped. It is worth the price valid on its day until it is Paid. Paused and Ended Subscriptions make none; a Trial makes its first on the day it starts billing.

**Overdue**:
A Due Payment whose day is before today, on the Household's own calendar day. A Payment due today is Due, not overdue. Overdue Due Payments stay listed until someone acts on them.

**Paid** and **Skipped**:
How a Due Payment is confirmed. Paid carries the amount that was really charged (the scheduled price unless the person types another) and is never changed by a later Price change. Skipped means nothing was charged. Either can be undone, which puts the Payment back to Due.

**To confirm**:
The Household's list of Due Payments, oldest first, each one tap from Paid. Owners and Editors confirm every Subscription's Payments, and a Contributor those of the Subscriptions they hold.

**Monthly equivalent**:
A Subscription's cost spread evenly per month, so a yearly 120 EUR plan counts as 10 EUR. It is the headline figure.

**Due this month**:
The cash view: the amount actually charged in the current month.

**Coming up**:
The dashboard list of each Subscription's next payment in the next 30 days, in the Household's time zone. Trials, Paused and Ended Subscriptions are not in it.

**Will start billing**:
The dashboard line of Trials set to convert, with the price each will first pay and from when. It is information and never part of a total.

**Statistics**:
The page that says where the money goes: the cost by Category, by Member (the Holder) and by Payment method over the last 12 or the next 12 months, and the cost of each of those 24 months. The unit is cash, what is charged in a month as the payments fall, not the Monthly equivalent. It covers only the Subscriptions the person may see and says so; each currency is on its own, with a converted view only while exchange rates are on. Every chart is a picture of a table that holds the same numbers. (ADR 0032)
_Avoid_: Reports, analytics

**Calculated** and **Recorded** (statistics):
What a period of the statistics is made of. Calculated is worked out from prices and cycles, as every figure is in Projected mode and every month before recording began or after today. Recorded is read from the Household's stored Payments, at the amount paid. A month that holds days of both is said to be "Recorded and calculated", in words and in the table. (ADR 0032)

**Main currency**:
The currency a Household thinks in, chosen and changed by an Owner. It is the default currency of new Subscriptions, the currency Budgets are in, and the currency of the converted total. Changing it changes only what is converted and shown, never a price anyone entered.

**Exchange rate**:
The value of one currency in another on a day, published by the ECB and fetched from the Frankfurter API by an Instance Admin's switch. It belongs to the platform and carries no Household data. A day without a published rate (weekend, holiday) takes the latest one before it, and a rate that is too old is not used. Off by default. (ADR 0023)
_Avoid_: Currency conversion rate, FX

**Converted total**:
The single figure in the main currency that the dashboard shows when exchange rates are on and every currency has a rate, told with the date of its rates and with the amounts per currency one click away. If any currency has no rate there is no converted total, and that currency is named. A Paid Payment keeps the rate it was converted at. (ADR 0023)

**Budget**:
A monthly amount in the Household's main currency for the whole Household, one Category, or one Member (by Holder); there is at most one for each. Household and Category Budgets are shown to Owners and Editors only; a Member's Budget is also shown to that Member's User. It has no currency of its own: it follows the main currency. (ADR 0026)

**Use** (of a Budget):
The Monthly equivalent of the Active, Cancelled and Trial-converting Subscriptions in the Budget's scope, at the price valid today, in the main currency. Other currencies are converted at the latest rate and the screen says from which day; with exchange rates off only Subscriptions in the main currency count, and the screen says so. A Budget is over when its Use is above its amount. (ADR 0026)

### Connections

**Connection**:
An outbound call the platform makes, such as sending email. Each is off until the Instance Admin makes it available. A Connection that carries Household data is also off until an Owner switches it on for the Household, after reading what it sends. Account emails (password reset, verification) carry no Household data and depend only on the mail setup. Exchange rates carry none either and are a platform switch only: the Instance Admin turns them on and no Owner is asked.
_Avoid_: Integration, channel

**Website icon**:
The Connection that fetches the icon of a Subscription's website to use as its Logo. It carries Household data, because the website is asked for it: the Subscription's site goes to that site. The Instance Admin makes it available, an Owner switches it on for the Household after reading the Disclosure, and it is asked only when someone who may edit the Subscription presses the button. (ADR 0024)

**OIDC provider**:
The one identity provider (such as Authentik or Keycloak) an Instance Admin connects so that people can sign in with an account they already have. A platform Connection that is off until the Instance Admin turns it on and that carries no Household data. Signing in through it identifies a User only: it makes no Household, joins none, and an address nobody has here is refused unless registration is open or an Invite waits for it. It is never an Instance Admin's second factor. (ADR 0028)
_Avoid_: SSO, social login, single sign-on

**Disclosure**:
The plain statement of what a Connection sends: which messages, what data each holds, who receives them and through which server. An Owner confirms it before switching a Connection on, and confirms again when the server or the data or recipients in it change.

### Reminders

**Reminder**:
A notice about an upcoming or overdue event: upcoming payment, cancel-by deadline, trial ending, resuming, or (Recorded mode only) an overdue Payment. Sent by email, once, to every Owner and to the User of the Subscription's Holder, only while the email Connection is on for the Household. An overdue Payment is told on its first overdue day and once more a week later if it is still unconfirmed, then no more. A Subscription that does not renew by itself is told as "renew by", not "payment on". (ADR 0018)

**Needs action**:
The dashboard list of Trials ending or cancel-by dates approaching, Paused Subscriptions about to resume, Cancelled Subscriptions about to end, overdue Due Payments (Recorded mode, one line per Subscription, asked "did it go through?" and answered in place), and Subscriptions that do not renew automatically whose payment date has passed. Nothing else. A Subscription is listed once, for its cancel-by date if it has one in reach and otherwise the date that falls first, when that date is within the Reminder lead time (a "renew by" date that has passed stays listed).

**Reminder lead time**:
How many days before an event a Household wants to hear about it: when it joins the Needs action list and when a Reminder is sent. 3 days by default; an Owner can change it for their Household.

**Follow**:
A standing request by a User to receive Reminders for the whole Household, one Member, or one Subscription. Possible only for what that User can see.

### Appearance and formats

**Theme**:
How a User wants the app to look: Light, Dark, or Follow my device (the default). A personal setting; it never touches a Household. A high-contrast theme is not yet built.
_Avoid_: Skin, mode (a Household's tracking mode is Projected or Recorded)

**Formats**:
How a User reads numbers, dates and times: the number format (which marks separate decimals and thousands), the date format (the order of day, month and year), the first day of the week and a 12 or 24-hour clock. Personal settings that default to the habits of the User's language. They change how a figure or a day is written on a screen or in an email to that User, never what is stored, and never an Export, which keeps ISO dates and plain decimals.
_Avoid_: Locale (that is the language), region

### Export

**Export**:
A download of a Household's data in open formats: JSON, and CSV as a ZIP file with one file per list. It holds only what the requesting User may read, decrypted for them at that moment, and never anything of another Household. An Owner may instead export the whole Household. The formats and their version are in `docs/export-format.md`.
_Avoid_: Backup (a platform-wide, Instance Admin matter), report
