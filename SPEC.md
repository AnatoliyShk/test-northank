# SPEC: Northbank ZA in Partners Summary

## Goal

Import Northbank ZA's Affiliate Report CSVs so that `GET /reports/partners-summary` shows the same daily totals as the partner portal, then backfill the last year.

## Data flow

```
Northbank CSV ──► php artisan partners:import-northbank {path}
                    1. read + validate the whole file (nothing written yet)
                    2. map rows → partner_reports rows
                    3. one DB transaction:
                         delete partner='northbank' rows for the days in the file
                         insert the file's rows (in chunks of 500, so a year-long file
                         stays under SQLite's limit on values per statement)
              ──► partner_reports (existing table, no schema change)
              ──► GET /reports/partners-summary?partner=northbank&day=YYYY-MM-DD (unchanged)
              ──► dashboard
```

### Command

```
php artisan partners:import-northbank {path} {--dry-run}
```

| Part | Meaning |
|---|---|
| `path` | Path to one Northbank CSV file, absolute or relative to the current directory |
| `--dry-run` | Validate the file and print the daily totals it would write, without changing the database |

- **Exit code 0:** the file was imported; prints the days replaced and the rows inserted.
- **Exit code 0 with `--dry-run`:** the file is valid; prints the days and per-day totals it would write, and nothing is written.
- **Exit code 1:** the file was rejected (missing, unreadable or malformed); prints the reason (and the line number when a row is at fault), and the database is unchanged.

### Mapping (CSV → `partner_reports`)

| CSV column | Column | DB type | Rule |
|---|---|---|---|
| — | `partner` | string | constant `northbank` |
| Report Date | `day` | date | strict `DD/MM/YYYY` → `YYYY-MM-DD`; partner's local calendar day, no timezone shift |
| Tracking ID | `code` | string | trimmed, otherwise stored as given (case-sensitive) |
| — | `campaign` | unsigned integer, nullable | `NB-A` → 101, `NB-B` → 202, anything else → `NULL` (unassigned) |
| Sign Ups | `registrations` | integer | non-negative integer |
| First Depositors | `first_deposits` | integer | non-negative integer |
| Net Commission (ZAR) | `commission_minor` | big integer | signed, exactly 2 decimals → integer cents (`-0.75` → `-75`), parsed as a string, never as a float |

### Snapshot rule

A file is the complete truth for every day it contains. Importing it replaces all Northbank rows for those days, and leaves days outside the file alone. Example from the fixtures: `NB-OLD` is in `initial.csv` for 2026-06-02 but not in `replacement.csv`, so after the replacement it is gone; 2026-06-03 is not in `replacement.csv`, so it keeps its data from `initial.csv`.

**Repeating a delivery is safe.** Importing the same file again deletes exactly the rows the previous run inserted and inserts them again, so the result is identical. Because everything happens in one transaction, an interrupted run leaves the previous state, and the operator just runs it again. (Replaying an *older* file after a newer one is a different case; see open question 3.)

### Validation (any failure → non-zero exit code, database untouched)

- The header matches exactly (a UTF-8 BOM and CRLF line endings are tolerated). The header is the first non-blank line.
- A UTF-8 BOM is an invisible marker (bytes `EF BB BF`) that tools such as Excel put at the start of a file. It isn't whitespace, so trimming doesn't remove it, and left in place it makes the first column read as `\uFEFFReport Date`, failing the header check on a valid file. It is removed from the start of the file first, before trimming and the blank-line check, so a BOM followed by spaces or by a blank line before the header still works.
- Every row has 5 fields; blank or whitespace-only lines are ignored; every field is trimmed of surrounding spaces before the checks below.
- Dates are real calendar dates (`31/02/2026` is rejected).
- Tracking ID is not empty (after trimming).
- Counts are whole numbers of 1–9 digits (0 to 999,999,999); commission matches `-?digits.dd` with 1–15 digits before the point. Without these limits a value like `99999999999999999999` would be silently capped at PHP's largest integer instead of rejected.
- No duplicate (day, tracking ID) within one file: rejected rather than summed, since we can't tell which row is correct.
- At least one data row: a header-only or empty file is probably a truncated delivery, so it is rejected.

The error message names the problem and, for a row, its line number. *Known limit:* the line number counts CSV records, not physical lines. A quoted field containing a newline (valid CSV, not seen in Northbank files so far) shifts every later line number, so it may not match what an editor shows.

Every file problem throws `App\Exceptions\CsvImportException` (extends `RuntimeException`); the command catches only that type and shows its message. Any other failure (a bug, a locked database) is not caught: Laravel shows the full error, the exit code is non-zero, and the transaction rolls back.

## Acceptance checks

Each check is a feature test in `tests/Feature/NorthbankImportTest.php`, asserting the endpoint's JSON.

1. After importing `initial.csv` and then `replacement.csv`, the endpoint's campaign rows for each day sum to `portal.csv`:

   | Day | Registrations | First deposits | Commission (ZAR) |
   |---|---|---|---|
   | 2026-06-02 | 18 | 3 | 169.70 |
   | 2026-06-03 | 4 | 0 | 0.00 |

   Exact endpoint `data`, as `{campaign, registrations, first_deposits, commission_minor}` (commission in cents):

   - 2026-06-02: `[{campaign: null, 2, 0, -75}, {101, 11, 2, 12045}, {202, 5, 1, 5000}]`
   - 2026-06-03: `[{101, 4, 0, 0}]`

   Check 1 is also the correction check: with `NB-OLD` still present, the unassigned row for 2026-06-02 would be `{null, 5, 1, 1925}`, and 2026-06-03 must keep its `initial.csv` data.

2. **Replay:** importing the same file twice gives identical endpoint output.
3. **Failed import:** after importing `initial.csv` and `replacement.csv`, import a file for 2026-06-02 whose *last* row is malformed (and one file per validation rule). Each fails with a non-zero exit, and the endpoint output for both days is identical to before the attempt.
4. **Dry run:** `--dry-run` on a valid file exits 0 and leaves the endpoint output unchanged; on a malformed file it fails exactly like a real import.
5. **Existing consumers:** the response shape is unchanged; `PartnerSummaryTest` (the legacy partner) still passes untouched.
6. **Tolerated input:** a copy of `replacement.csv` saved with a UTF-8 BOM, CRLF line endings and spaces around `NB-A`, imported after `initial.csv`, exits 0, and the endpoint data matches check 1.

## Open business questions (provisional recommendations)

1. **Partner name** (the `partner` column and `?partner=` in the endpoint URL). The README doesn't define it. *Recommendation:* `northbank`, lowercase like the existing `legacy` partner; confirm with Operations before enabling. It is defined once, as a constant in the import command, and the tests reuse that constant. Renaming later means changing that one line plus a one-off data update in `php artisan tinker`: `DB::table('partner_reports')->where('partner', 'northbank')->update(['partner' => '<new>'])`.
2. **Day boundaries.** Dates are in Northbank's local reporting calendar (README). *Assumption:* that is South Africa Standard Time (SAST, UTC+2), inferred from "ZA" and ZAR, not stated. The CSV holds daily totals without times, so they can't be converted to another timezone. *Recommendation:* store them as-is. *Assumption:* the portal uses the same calendar, since its daily totals match the CSV days exactly in the fixtures; confirm with Operations. If other partners on the dashboard use a different calendar (e.g. UTC), the same date covers slightly different hours for each partner.
3. **Out-of-order or late re-delivery.** Last import wins, so re-importing `initial.csv` after `replacement.csv` would bring back the old 2026-06-02 data. *Recommendation:* operators import files in delivery order (by date received).
4. **Unknown tracking codes.** These are stored with their code and `campaign = NULL`; the endpoint merges all of them into one unassigned row. *Recommendation:* that is enough for totals to match the portal. Ask Operations whether the dashboard needs a breakdown per code, and who assigns `NB-X` to a campaign.
5. **A day emptied by a correction.** A file replaces only the days it contains, and a day with no rows can't be in a file, so it can never be cleared. Example: if all 2026-06-03 activity is reversed and Northbank leaves that day out, the dashboard keeps showing 4 registrations while the portal shows 0. *Recommendation:* ask Northbank to send such a day with zero-value rows (e.g. `03/06/2026,NB-A,0,0,0.00`), which the import already handles; the backfill's per-day portal comparison catches any day where this didn't happen.
