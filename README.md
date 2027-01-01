# Abonemen

A privacy-first subscription tracker for households, built to be self-hosted. It never touches a bank account, it encrypts the personal data it stores, and it is built to work for everyone, whatever their abilities or device.

Abonemen is under development and has no release yet. The plan is in [`docs/scope.md`](docs/scope.md), the vocabulary in [`GLOSSARY.md`](GLOSSARY.md), and the decisions behind it in [`docs/adr/`](docs/adr/).

## Requirements

- PHP 8.3 or newer, with the SQLite extension
- [Composer](https://getcomposer.org)
- Node.js 22 or newer

## First-time setup

```bash
git clone https://github.com/muliacode/abonemen.git
cd abonemen
composer setup
```

`composer setup` installs the dependencies, creates your `.env` file, generates the application key, **the master key and the setup token**, creates the SQLite database, runs the migrations and builds the assets. It is safe to run again: an existing key or token is never replaced.

Then start the app:

```bash
composer dev
```

### Creating the first Instance Admin

A new instance has nobody who can run it, and registration is closed. Open `/setup`, enter the **setup token** (`ABONEMEN_SETUP_TOKEN` in your `.env`), the name, email address and password of the first Instance Admin, and two choices: whether the Instance Admin section requires a second factor (on, recommended) and whether anyone can register (off). If the instance has no master key yet, setup makes one and saves it in `.env`. That person is signed in, gets a Household of their own like anyone who registers, and is taken straight to one more step that cannot be skipped: backing up the **recovery key** (see below). Then `/setup` disappears for good: once an Instance Admin exists it answers 404, and it does not exist at all while no token is configured. Make a token with `php artisan setup-token:generate --write`.

### The Instance Admin section

An Instance Admin runs the instance. The section has eight pages: **Households** (how many there are, with each one's creation date, number of Users and a rounded size; nothing about what is inside), **Platform health** (totals of Households, Users, Subscriptions, database size and failed jobs, refreshed every few minutes, and never a count of one Household's Subscriptions or Members, [ADR 0027](docs/adr/0027-platform-health-is-aggregates-only-and-coarse.md)), **Users** (find one by their exact email address, make or remove Instance Admins, create a User, make a reset link), **General** (registration, the second factor requirement, how forgotten passwords are handled and the defaults for new Households), **Connections**, **Email**, **Keys** (whether the master key and the recovery key are set, and where the recovery key is made or replaced) and **Server**. An Instance Admin cannot read anything inside a Household, and being one gives no access to any of them ([ADR 0003](docs/adr/0003-instance-admin-boundary-is-policy-not-cryptography.md)).

- The section lives under `/instance`. Set `ABONEMEN_ADMIN_PATH` to put it somewhere else; the app refuses to start if the path would hide a page it already has. The path is a first line of quiet, not a lock: to everyone who is not an Instance Admin it answers 404, and the real protection is signing in plus a second factor.
- An Instance Admin confirms their password to enter it, as for Settings > Security (once, then not again for a few hours: `AUTH_PASSWORD_TIMEOUT`), and enters only after setting up two-factor authentication or a passkey under Settings > Security, unless the instance chose not to require it (General). Turning that requirement off asks for your password; it is your own security decision.
- **General** also holds the language, currency and time zone a new Household starts with. They begin as what the installer was using, and changing them never touches Households that exist.
- **Forgotten passwords** are handled one of two ways, chosen on General: by email (the default while email works; it cannot be chosen until email is set up), or by asking you. In the second mode the public "forgot password" page only tells people to ask the instance operator: it sends nothing and does not reveal whether an address has an account. Either way, Users > find the User > **Create a reset link** gives you a single-use link to hand over yourself. It works once, for an hour, and a newer link replaces it. It lets whoever holds it choose a new password; it signs nobody in, it does not lower their second factor, and it ends their other sessions. While email works they also get a plain notice that their password was changed; without email, the list below is the only trace. You never see or set the password, and every link and use is listed at the bottom of Users (who, for whom, when, used or not; no links, no passwords). Protected data is not affected by a reset: its keys do not come from a password ([ADR 0025](docs/adr/0025-a-forgotten-password-is-reset-by-email-or-by-a-single-use-link-from-an-instance-admin.md)).
- **Connections** lists everything the instance sends out and whether it is on. Nothing leaves the server by default. Email to Households (invitations and Reminders, which carry Household data) needs two switches: you make it available here, which you can only do while email is set up, and then an Owner switches it on for their Household under Settings > Households > Connections, after reading what it sends and which mail server it goes through. You see how many Households use it, never which. If you change the mail server, Households must confirm again before email resumes for them ([ADR 0007](docs/adr/0007-household-connections-need-current-consent-and-are-gated-at-send-time.md)). Account emails (password resets, verification links, the test email) carry no Household data, so they depend only on email being set up.
- **Email** sets up SMTP so that password resets and verification emails reach people. Until it is set up, emails are only written to a log. What you save there wins over `MAIL_*` in `.env`, "Go back to .env" forgets it, and the password is stored protected with the master key and never shown again. A test email goes to your own address. If you run a queue worker, restart it after changing email settings.
- **Server** is read-only: the address you visit against `APP_URL`, the type of database, whether the keys are set (never their values), where email settings come from, and the queue and cache drivers. The database, `APP_URL` and the keys stay in `.env` on purpose: the app's own settings live in the database, and a different `APP_URL` silently breaks every passkey. The page warns when `APP_URL` does not match the address you are on, and shows the line to change.
- A **Get started** block on the Households page lists what is still open (email, an address mismatch) and goes away when nothing is left.
- Registration is closed by default. Until an Instance Admin opens it, `/register` explains that it is closed and the sign-up links are hidden. When it is open, a new User gets a Household of their own, with them as Owner.
- The last Instance Admin cannot be removed, and cannot delete their own account.

### Your keys: the master key and the recovery key

Abonemen stores names, email addresses and everything a Household enters encrypted. Two keys stand behind that, and **as the Instance Admin you are responsible for both**. Nobody, including the people who wrote Abonemen, can get your data back if both are lost.

- The **master key** lives in your `.env` file as `ABONEMEN_MASTER_KEY` and nowhere else. It unlocks every Household's data.
- The **recovery key** gets the master key back if that file is lost. It is shown once, when you set up the instance, and Abonemen does not keep it. **Setup cannot be finished until you have backed it up**: you save it (or download it as a text file) and type three of its groups back to show that you can read your copy.

What to do with them:

- **Keep a copy of the master key** somewhere safe, apart from the database and its backups. Whoever has both the database and the master key can read everything.
- **Keep the recovery key somewhere else again**, such as a password manager or paper at home, apart from the server and from database backups. Anyone who has it and a copy of the database can read everything, so do not share it.
- **Never replace the master key on a database that holds data** by hand. A different key makes the existing data unreadable, and the app stops with a clear error instead of showing garbage. `php artisan master-key:generate --write` therefore leaves an existing key alone, refuses to make a key for a database that already holds data, and the first-run setup does the same.

To make a key by hand, for example for a server's environment settings, run `php artisan master-key:generate` and copy the line it prints into `ABONEMEN_MASTER_KEY`. On a new install you do not need to: setup makes the master key when there is none. The app refuses to protect or read data without a valid key, and tells you how to make one. If the key in `.env` is not the one the install was made with, signing in and registering say "the master key does not match" rather than "the password is wrong".

The **Keys** page in the Instance Admin section shows whether each key is set (never the keys themselves), and is where an instance that was installed before recovery keys existed makes its recovery key, without downtime, and where any recovery key is replaced. Until then the General page shows "Recovery key: not set up".

#### If the master key is lost

Run `php artisan master-key:recover --write` on the server. It asks for your recovery key (typed, not shown) and puts the master key back in `.env`; without `--write` it prints the key for you to place yourself. It does nothing when the master key in the environment already works. If you think the key may have been seen by someone else, change it next.

#### Changing the master key

Make a fresh backup of the database and a copy of the current master key first, then:

```bash
php artisan master-key:rotate --dry-run                       # checks it can be done, changes nothing
php artisan master-key:rotate --backup-confirmed --write      # wraps every key again under a new master key
```

Rotation wraps the Household keys, the keys for sign-in data and the key check under the new master key in one database transaction, so it is all or nothing: if anything fails, nothing is changed and the old key keeps working. No data is re-encrypted, so it takes seconds. The app is in maintenance mode while it runs. `--write` saves the new key in `.env`; without it the new key is printed once for you to place, and the app stays in maintenance mode until you have (`php artisan up`). Restart any queue worker afterwards so that it reads the new key. Your recovery key keeps working: it is not changed by rotating the master key. Rotation does not make a copy of the database that leaked together with the old master key unreadable; it protects a key that was held or backed up carelessly. The application key (`APP_KEY`) is separate and is not changed.

#### Changing the recovery key

Make a new one on the Keys page, or with `php artisan recovery-key:rotate`. The old one keeps working until you have typed three groups of the new one back, and then stops working. Do this when the recovery key may have been seen by someone else, or when your copy is lost while the master key still works.

The design and what each key can and cannot do is in [ADR 0030](docs/adr/0030-the-recovery-key-only-gives-the-master-key-back-and-the-master-key-only-wraps-other-keys.md).

### Sessions and mail in development

Sessions are encrypted (`SESSION_ENCRYPT=true`). In development, mail is written to the log (`MAIL_MAILER=log`), so password-reset and verification links, which contain the email address, appear in `storage/logs`. Configure a real mail provider before using the app with other people.

## Languages

Abonemen is available in English, Dutch (`nl`), Indonesian (`id`), French (`fr`) and German (`de`). Each person picks theirs under Settings > Language; until they do, the language their browser asks for is used, and emails go out in the recipient's language.

Texts are written in English where they are used, as `__('Some text')`, and translated in `lang/{code}.json`. A text missing from a language shows in English, and a test (`TranslationCompletenessTest`) fails and lists what is missing, so adding a screen means adding its texts to the four files. Messages from Laravel itself (validation, passwords, emails) come from the [`laravel-lang`](https://github.com/Laravel-Lang/lang) package: `php artisan lang:update` fetches improvements, and the files in `lang/` are generated, so they are left out of code-style checks.

## Accessibility

Abonemen meets WCAG 2.2 level AA, in the light and the dark theme. [`docs/accessibility.md`](docs/accessibility.md) holds the patterns to build screens with, the definition of done for a new screen, the Flux views we override and the manual checklist. Structure, forms, colour contrast and the Flux overrides are checked by tests, so a screen added without following the patterns fails them.

## Existing local database

While Abonemen is unreleased the migrations are still being edited in place. If you have a database from an earlier version, rebuild it: `php artisan migrate:fresh`. There is nothing to migrate yet.

## Checks

```bash
composer test        # lint, static analysis and the test suite
composer lint        # fix code style
```

## Licence

[EUPL-1.2](LICENSE.md).
