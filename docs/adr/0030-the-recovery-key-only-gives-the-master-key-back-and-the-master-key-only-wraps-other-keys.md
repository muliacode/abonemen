# The recovery key only gives the master key back, and the master key only wraps other keys

ADR 0005 makes the Instance Admin responsible for the master key and the recovery key. This records what those keys are, what each can and cannot do, and how they are set up, changed and recovered, so that a lost key is a procedure and not a disaster.

## The keys

| Key | Where it lives | What it protects |
| --- | --- | --- |
| **Master key** (`ABONEMEN_MASTER_KEY`, 32 random bytes) | The environment (`.env`), never the database | It wraps the keys below, and nothing else. It never seals a Household's data itself. |
| **Household data key** (one per Household, random) | `households.data_key`, wrapped by the master key | Every protected value of that Household. |
| **Platform key** and **blind index key** | `instance_keys`, wrapped by the master key | Sign-in data (names and emails of Users), sealed platform secrets such as the mail password, and the blind indexes that find a User by email. |
| **Key check** | `instance_keys`, a fixed marker sealed by the master key | Nothing. It proves that the master key in the environment is the one the install was made with. |
| **Recovery key** (an X25519 secret key, shown as 14 groups of four letters and digits) | Nowhere on the server. The Instance Admin keeps it. | It opens a copy of the master key that is kept sealed to its public half in `instance_keys`. |

Because every protected value sits under a Household key or the platform key, and the master key only wraps those, **changing the master key wraps a handful of keys again and re-encrypts no data**. That is what makes rotation fast, safe to repeat and all-or-nothing.

Before this decision the platform key and the blind index key were derived from the master key on every use. An install made that way keeps working unchanged: a missing row reads as the derived value, and storing it wraps the same 32 bytes, so no stored value or index changes. A new install stores them at setup; an existing install does when it is migrated, if it holds data and the configured master key opens it.

## What the recovery key can and cannot do

- **It can give the master key back.** `php artisan master-key:recover` opens the sealed copy with the recovery key and hands the master key back (printed, or written to `.env` with `--write`). With the master key back, everything is readable again.
- **It cannot read data.** It opens nothing but the master key, and the master key opens nothing without the database. Someone who holds only the recovery key has nothing to read; someone who holds the recovery key and a copy of the database can read everything, exactly as with the master key, so it is kept like the master key and apart from the database and its backups.
- **It cannot be recovered.** The server keeps only its public half. If the recovery key is lost while the master key still works, make a new one (Keys page, or `php artisan recovery-key:rotate`); the old one stops working when the new one is confirmed. If both are lost, the data cannot be read by anyone.
- **It survives changing the master key.** The master key is sealed to the recovery key's public half (a libsodium sealed box), which needs no secret. Rotation therefore seals the new master key to the same public key, and the recovery key the Instance Admin wrote down keeps working. A new Household needs nothing from it either.

Rejected: a recovery key that wraps every Household key a second time. The server would need the recovery key at every Household creation, or would have to keep it, which defeats it.

## Setting it up, and not skipping it

- **A new install** makes the master key if there is none and the install holds no data (`.env` is written; the key is never printed), stores the key check and the platform keys, and marks the recovery key as required. Until it is backed up, every page of the first Instance Admin leads to the step. It shows the key once, offers it as a text file, and keeps it only in that Instance Admin's encrypted session until it is confirmed, thrown away or the session ends. It is confirmed by typing three requested groups back from the copy the person saved, so clicking Next is not enough. Only then the server stores the public half and the sealed master key, and forgets the secret.
- **Never a silent new key.** If no master key is configured and the database already holds Households or Users, setup and `master-key:generate --write` refuse and say to restore the key or use `master-key:recover`. A configured key that is not valid, or does not match the key check, stops setup the same way.
- **An install from before recovery keys** is not blocked. The General page shows a quiet "Recovery key: not set up" line to Instance Admins until one is made, on the Keys page, with no downtime: nothing is stored or changed for Households.

## The key check

A wrong master key otherwise looks like a wrong password: the blind index of the email differs, so no account matches, and registering under it would make accounts that could never be read. The key check is sealed once with the master key and checked where that matters: signing in, registering and asking for a password reset (`ProtectedUserProvider`, `CreateNewUser`) and setup. A mismatch stops with "The master key does not match…", not "These credentials do not match". An install without a check (made earlier, and not yet adopted) behaves as before.

## Changing the master key: `master-key:rotate`

- Generates a new key and wraps every Household key, the platform keys and the key check again, and seals the new master key to the recovery key's public half, **in one database transaction**. It reads everything back with the new key before committing. If anything fails, or a Household appears that is still wrapped by the old key, the whole transaction is undone: no key was changed and the old master key still works. Running it again is safe.
- Refuses without `--backup-confirmed` (a fresh backup of the database and of the current key), because it changes the foundation of all the data, and saving the new key in `.env` is the one step outside the transaction. `--dry-run` does all of it and rolls back. With `--write` it first checks that `.env` can be written, and writes the new key only after the commit; without it the new key is printed once for the operator to place. The app is put into maintenance mode for the duration, so that no Household is made under a key that is about to go, and stays in maintenance mode if the new key could not be saved, until the operator has set it.
- **What it does not do:** it does not re-encrypt data. The Household keys stay the same random keys. If a master key was exposed together with a copy of the database, rotating does not make that copy unreadable, because the copy holds the Household keys, wrapped by the old master key. Re-encrypting everything under new Household keys is a larger, separate step that this does not offer. Rotation protects a master key that was held or backed up carelessly, and it is how the key is moved after a recovery. The application key (`APP_KEY`, sessions and two-factor secrets) is a separate key and is not touched.

## Backups

A database backup includes `instance_keys`, so a restored database plus the master key, or the recovery key to get it back, is a working instance. A backup must never be stored with either key.

## The boundary

The Keys page and the commands are for the Instance Admin, behind the second factor and the password like the rest of the section. The page shows whether each key is set and never a key. The Instance Admin boundary is still policy and not cryptography (ADR 0003): whoever runs the server can read `.env`.
