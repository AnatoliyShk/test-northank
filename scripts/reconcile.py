#!/usr/bin/env python3
"""Compare the Partners Summary endpoint with the partner portal's daily totals.

For every day in the portal CSV, sums the endpoint's campaign rows and compares
registrations, first deposits and commission (in cents). Independent of the
Laravel code: it only reads the endpoint's JSON and the portal file.

Exit code 0: every day matches. Exit code 1: any mismatch or error.

Usage:
    python3 scripts/reconcile.py fixtures/portal.csv [--base-url http://127.0.0.1:8000] [--partner northbank]
"""
import argparse
import csv
import json
import re
import sys
import urllib.error
import urllib.parse
import urllib.request

FIELDS = ("registrations", "first_deposits", "commission_minor")


def cents(zar):
    """'169.70' -> 16970, '-0.75' -> -75, via string digits (no float rounding)."""
    m = re.fullmatch(r"(-?)(\d+)\.(\d{2})", zar.strip())
    if not m:
        raise ValueError(f"invalid amount {zar!r}, expected e.g. 12.34")
    value = int(m[2] + m[3])
    return -value if m[1] else value


def dashboard_totals(base_url, partner, day):
    query = urllib.parse.urlencode({"partner": partner, "day": day})
    request = urllib.request.Request(
        f"{base_url.rstrip('/')}/reports/partners-summary?{query}",
        headers={"Accept": "application/json"},
    )
    with urllib.request.urlopen(request, timeout=10) as response:
        rows = json.load(response)["data"]
    return tuple(sum(row[field] for row in rows) for field in FIELDS)


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("portal_csv")
    parser.add_argument("--base-url", default="http://127.0.0.1:8000")
    parser.add_argument("--partner", default="northbank")
    args = parser.parse_args()

    checked = mismatches = 0
    try:
        with open(args.portal_csv, newline="", encoding="utf-8-sig") as f:
            for row in csv.DictReader(f):
                day = row["day"]
                portal = (int(row["registrations"]), int(row["first_deposits"]), cents(row["commission_zar"]))
                dashboard = dashboard_totals(args.base_url, args.partner, day)
                checked += 1
                if dashboard == portal:
                    print(f"OK    {day}  {portal}")
                else:
                    mismatches += 1
                    print(f"DIFF  {day}  dashboard={dashboard}  portal={portal}")
    except (OSError, KeyError, ValueError, urllib.error.URLError) as e:
        print(f"ERROR {e}", file=sys.stderr)
        return 1

    if checked == 0:
        print("ERROR portal file has no days", file=sys.stderr)
        return 1
    print(f"{checked} day(s) checked, {mismatches} mismatch(es); values are (registrations, first_deposits, commission_cents)")
    return 1 if mismatches else 0


if __name__ == "__main__":
    sys.exit(main())
