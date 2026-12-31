# Exports read through the read scope and are built from registered parts

An export is not a second way to read data. Everything it holds about Subscriptions starts from `ExportContext::subscriptions()`, which is `Subscription::readableBy()`, the same definition of "visible" as the lists (ADR 0002), so Visibility, when it arrives, narrows exports with no export code changing. The Owner's whole-Household export is the one place that skips that scope, behind its own policy ability (`exportWhole`, which delegates to the permission to manage the Household). An `ExportContext` can only be made through the policy, so a part cannot run for someone who may not export. The Instance Admin boundary (ADR 0003) holds because a User who is not a Member of the Household is refused before anything is read.

An export is a list of registered parts (`ExportRegistry::PARTS`), each a flat table of a name, columns and rows. The same rows become a JSON array and a CSV file, so a ticket that adds data (Price changes, lifecycle dates, Commitments) adds one part or one column and describes it in `docs/export-format.md`, without touching either writer.

Decisions that are easy to undo and so worth writing down:

- **CSV is a ZIP of CSV files, written by our own streaming writer.** A spreadsheet holds one table and an export has several lists. We write a stored (uncompressed) ZIP with data descriptors ourselves, because it streams without a temporary file and does not depend on the optional `zip` PHP extension. It refuses over 4 GB rather than write ZIP64.
- **CSV is UTF-8 without a byte order mark**, and formula-looking text cells are prefixed with a single quote. The cost is a changed leading character in the file, and spreadsheets that guess the encoding need an import instead of a double-click. The alternative, a BOM, would corrupt the first column name for every other reader.
- **Responses are streamed, read in chunks of 200 and sent `no-store`**, because they hold decrypted data for one person. File names hold only the Household's ID and date, never a typed name.
- **Members are listed by name, nickname and role only.** A User's email address is the User's own data; the personal export (1.0) is where it belongs.
