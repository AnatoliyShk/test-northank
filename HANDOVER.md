# Handover: Northbank ZA import

Northbank ZA's Affiliate Report CSVs are imported with one Artisan command and shown through the existing Partners Summary endpoint under the partner name `northbank`. Design and rules: [SPEC.md](SPEC.md).

## Runnable commands

Run everything from the app directory.

**One-time setup** (from the submitted source):

```sh
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
```

**Import the two deliveries, in delivery order:**

```sh
php artisan partners:import-northbank fixtures/initial.csv --dry-run
php artisan partners:import-northbank fixtures/initial.csv
php artisan partners:import-northbank fixtures/replacement.csv
```

- Exit code 0: imported (with `--dry-run`: valid, nothing written).
- Exit code 1: rejected; the message gives the reason, and the database is unchanged. Fix the file and run the same command again.
- Running the same file again is safe: the result is identical.

**See what the dashboard sees** (start the app in a second terminal with `php artisan serve`):

```sh
curl 'http://127.0.0.1:8000/reports/partners-summary?partner=northbank&day=2026-06-02'
```

**Compare every portal day with the dashboard** (needs `php artisan serve` running; Python 3, no extra packages):

```sh
python3 scripts/reconcile.py fixtures/portal.csv
```

It prints `OK` or `DIFF` per day and exits 1 on any mismatch, a wrong partner name or an unreachable app. Use `--base-url` for another address.

**Run the automated checks:**

```sh
php artisan test
```

## Final daily totals against the portal

After importing `initial.csv` and then `replacement.csv`:

| Day | Dashboard (sum of campaign rows) | Portal (`fixtures/portal.csv`) | Match |
|---|---|---|---|
| 2026-06-02 | 18 registrations, 3 first deposits, 16970 cents = 169.70 ZAR | 18 registrations, 3 first deposits, 169.70 ZAR | ✅ |
| 2026-06-03 | 4 registrations, 0 first deposits, 0 cents = 0.00 ZAR | 4 registrations, 0 first deposits, 0.00 ZAR | ✅ |

Endpoint output behind those totals (the `null` row is the unassigned code `NB-X`):

```json
2026-06-02: {"data":[{"campaign":null,"registrations":2,"first_deposits":0,"commission_minor":-75},{"campaign":101,"registrations":11,"first_deposits":2,"commission_minor":12045},{"campaign":202,"registrations":5,"first_deposits":1,"commission_minor":5000}]}
2026-06-03: {"data":[{"campaign":101,"registrations":4,"first_deposits":0,"commission_minor":0}]}
```

After `initial.csv` alone, 2026-06-02 was 18 / 4 / 193.45 ZAR. The correction removed `NB-OLD` and added `NB-X`, which is what brings it to the portal figure.

The same comparison runs automatically in `php artisan test` (`tests/Feature/NorthbankImportTest.php`).

## Checks before enabling the year-long backfill

**Before**
1. Confirm the open questions in [SPEC.md](SPEC.md) with Operations, especially the partner name `northbank` (the dashboard must request exactly this name).
2. Back up the database: `cp database/database.sqlite database/backup-$(date +%F).sqlite`.
3. List the files in **delivery order** (the date each was received, not the file name). An older file imported after a newer one overwrites the newer numbers with no error. Until the proposed import log exists (below), this order is controlled by hand.
4. Run `--dry-run` on every file. Any file that fails is fixed or sent back to Northbank before anything is imported.

**Pilot**
5. Import one month, compare every day with the portal, and only then continue with the rest.

**After**
6. Compare every imported day with the portal: export the portal's daily totals for the whole period in the same format as `fixtures/portal.csv` and run `python3 scripts/reconcile.py <export>.csv`. Any mismatch is investigated before enabling. A day the portal shows as 0 but the dashboard doesn't is usually a correction that left the day out of the file (SPEC open question 5).
7. Check that no days are missing between the first and last date.
8. List the unassigned tracking codes and ask Operations which campaign each belongs to:

   ```sh
   php artisan tinker --execute="dump(DB::table('partner_reports')->where('partner', 'northbank')->whereNull('campaign')->distinct()->pluck('code'))"
   ```

## Not built yet

### Import log (recommended next)

Today the operator has to keep the import order right by hand: importing an older file after a newer one silently brings the old numbers back (SPEC open question 3). An import log would let the command enforce the order itself.

- **What it records:** for every successful import, the file's hash (a fingerprint of its contents), its name, the delivery date, the time of import and the days it covered. This needs one new table; `partner_reports` and the endpoint stay unchanged.
- **What it blocks:** a file whose delivery date is older than the last import for any of its days is refused with exit code 1, naming the newer file. `--force` lets an operator override it on purpose.
- **What it needs from the business:** a reliable delivery date for each file. The CSV doesn't contain one, so either Northbank puts it in the file name, or the operator passes it (e.g. `--delivered=2026-06-05`). Operations should confirm which.
- **What it still allows:** re-importing the same file stays safe, because the same hash is recognised as a repeat, not an older delivery.
- **How to verify it:** feature tests that import `initial.csv`, then `replacement.csv`, then `initial.csv` again: the last import fails and the 2026-06-02 output is unchanged. Re-importing `replacement.csv` still succeeds, and `--force` overrides the block.

### Smaller items

| Item | Why it would help | How to verify it |
|---|---|---|
| Campaign mapping in config or the database instead of a constant in the command | Assigning a new code (e.g. `NB-X`) to a campaign would not need a code change | Feature test: add a mapping, re-import a file, and the code's row moves from `campaign: null` to the new campaign |
| Generic importer for other partners | Only needed when a second partner sends files in the same style | Existing Northbank tests pass unchanged through the generic version |
