# Backup export

Faktura keeps its data in the Nextcloud database and its documents in the
Files of the company's archive user. A backup of the Nextcloud server (e.g.
the Borg backup of Nextcloud AIO) covers both. The backup export adds a copy
that is **readable without Faktura and without Nextcloud**: one ZIP file per
company with all records as JSON and CSV and all invoices, e-invoices,
reminders and receipts. Useful

- as a second, independent backup next to the server backup,
- as the data of a tax audit in a machine-readable format during the
  retention period (AT 7 years, DE 10 years); the CSV files have no GDPdU
  `index.xml` yet (see ROADMAP, open questions),
- to move to another program.

The ZIP is stored in the same Nextcloud. To protect against the loss of the
server, sync the target folder to another machine with the Nextcloud desktop
client, or download a backup now and then.

## Settings

Company settings → **Backup** (owners only):

| Setting | Default | |
|---|---|---|
| Back up automatically | off | background job writes backups on its own |
| How often | weekly | daily, weekly or monthly |
| Target folder | `<invoice folder>/Sicherungen` | in the Files of the archive user (company settings → invoice folder, default `Faktura`) |
| Backups to keep | 12 | older backups made by Faktura go to the trash bin; 0 keeps all |

**Back up now** writes a backup into the target folder whether the schedule
is on or not; **Download a backup** builds one and downloads it without
storing it in Nextcloud. **Check** verifies a stored backup (see below).

The background job runs hourly and writes a backup when the interval has
passed (with 30 minutes of slack). It is not time sensitive: when the admin
has set `maintenance_window_start` in `config.php`, Nextcloud runs it in that
window, usually at night. With "AJAX" background jobs it only runs while
someone uses Nextcloud, so "Cron" is recommended. A failed backup shows its
error in the settings and notifies the archive user once; the job tries again
after 6 hours.

Only files named `Faktura-Sicherung-F<company id>-<date>_<time>.zip` are
ever deleted, and only beyond the number to keep. Other files in the folder
are left alone. Every backup (and every download) is recorded in the audit log
with its SHA-256 checksum.

Admins can use `occ`:

```sh
occ faktura:backup:run            # every company with automatic backups on
occ faktura:backup:run 3          # company 3, also when its schedule is off
occ faktura:backup:verify /path/to/Faktura-Sicherung-F3-2026-12-11_030512.zip
```

The MCP group "Backup" (off by default) offers the same: settings, back up
now, list and check backups.

## Format (version 1)

```
manifest.json        format, versions, company, row counts, SHA-256 of every other entry
README.txt           short description (German)
data/<table>.json    all rows of the company, one JSON array per table
csv/<table>.csv      the same rows for spreadsheets
files/…              files referenced by the data, path as in the archive user's Files
files/_other/…       files still held by another member (<file id>-<name>)
files/_logo/logo.*   logo of the invoice design
files.json           which row and column points to which file
```

`manifest.json`:

```json
{
  "format": "faktura-backup",
  "formatVersion": 1,
  "createdAt": "2026-12-11T02:05:12Z",
  "createdBy": null,
  "app": { "id": "faktura", "version": "0.4.4" },
  "nextcloud": "35.0.0",
  "company": { "id": 3, "name": "Muster IT e.U.", "countryCode": "AT" },
  "tables": { "faktura_documents": { "rows": 120, "json": "data/documents.json", "csv": "csv/documents.csv" }, "…": {} },
  "files": 240,
  "missingFiles": 0,
  "redacted": ["faktura_companies.mail_secret", "faktura_inbox_sources.secret"],
  "sha256": { "data/documents.json": "…", "files/Faktura/Rechnungen/2026/RE-2026-0001.pdf": "…" }
}
```

`createdBy` is the Nextcloud user for a manual backup and `null` for the
background job.

### Data

Every table of the app is included with all rows of the company (the
company itself from `faktura_companies`), in an order a restore can insert
them: master data first, documents, payments, expenses, inbox, audit log
last. Column names are those of the database (`snake_case`); values have
their type (numbers as numbers, flags as `true`/`false`, missing as `null`).

- Amounts are integer **cents** of the currency (`net_total`, `gross_total`,
  `net_amount`, `amount`, …): `11990` is 119.90.
- Quantities, prices per unit, rates and percentages ending in **`_e6`** are
  scaled by 1,000,000: `vat_rate_e6` `20000000` is 20 %.
- Dates are `YYYY-MM-DD`; timestamps (`…_at`) are Unix seconds (UTC).
- `customer_snapshot` and `company_snapshot` of a document are the frozen
  JSON of the parties at finalization; `payload` of the audit log is JSON.
- Passwords (sender account, receipt inbox mailboxes) are encrypted with the
  secret of the Nextcloud instance and useless elsewhere; they are left
  empty (`null`) and listed under `redacted`.

The CSV files hold the same rows: `;` as separator, UTF-8 with BOM (Excel
opens them directly), `1`/`0` for flags. Text that a spreadsheet would run as
a formula (starting with `=`, `+`, `-`, `@`) gets a leading `'`; the JSON
files keep the original.

### Files

All files the data points to: finalized invoices and credit notes (PDF/A-3
with embedded ZUGFeRD XML, plus the XML), reminders, expense receipts and
the original of receipts not yet booked. `files.json` lists each with its
file id, path in the ZIP, size, SHA-256 and the references, e.g.
`"faktura_documents#12.pdf_file_id"`. A file that was deleted in Nextcloud is
listed with `"missing": true` and counted in `missingFiles`.

## Checking a backup

"Check" in the settings, the MCP tool `verify_backup` and
`occ faktura:backup:verify` read `manifest.json` and

- compare every entry with its SHA-256 checksum,
- compare the number of rows of each data file with the manifest,
- warn about entries not listed in the manifest, tables this version knows
  but the backup does not contain (older backups), and files that were
  already missing when the backup was made.

To check without Faktura: `sha256sum` each entry against the `sha256` map.

## Restore

There is no import yet (ROADMAP). Because the data is complete and
documented, a restore into an empty company is possible: insert the tables
in the order of `tables`, mapping the old ids to new ones, upload the files
from `files/` and set the file id columns to the new file ids via
`files.json`. Finalized documents must keep their number, content hash and
audit chain; that is why the import will be a separate, carefully tested
step. Until then, the server backup is the way to restore Faktura itself;
the backup export is the way to get at the data without it.
