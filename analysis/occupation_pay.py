"""Estimate full-time pay by occupation for the Detailed workplace planner.

ABS Employee Earnings and Hours (EEH) publishes full-time pay only for ANZSCO
minor groups (cube 13), and pay by unit group only for all employees, part-time
included (cube 11). This splits each group's full-time average between its
occupations:

  1. hourly pay = weekly total cash earnings of all employees (cube 11, May 2025)
     / average weekly hours actually worked (Labour Force EQ08, mean of 2024-25);
  2. occupation estimate = group full-time average x hourly pay
     / the group's hours-weighted hourly pay.

Kept only where the ABS standard error is 10% of the figure or less, and limited
to 25% either side of the group average. Other occupations keep the group average.
The result is an estimate, not a published ABS figure. It assumes full-time and
part-time staff in an occupation earn similar hourly pay, and cube 11 includes
overtime, which the group average does not.

Run: python -I analysis/occupation_pay.py CUBE11.xlsx CUBE13.xlsx
(63060DO011_202505.xlsx and 63060DO013_202505.xlsx from the EEH May 2025 release).
Rewrites plugin/ai-workwatch/data/occupation-pay.json; running it again gives the same file.
"""
import csv
import json
import re
import sys
from pathlib import Path

import openpyxl

ROOT = Path(__file__).resolve().parent.parent
PAY = ROOT / "plugin/ai-workwatch/data/occupation-pay.json"
QUARTERS = [f"{y}-{m}" for y in (2024, 2025) for m in ("02", "05", "08", "11")]
MAX_RSE, LIMIT = 0.10, 0.25


def column(path, sheet, col):
    out = {}
    for r in openpyxl.load_workbook(path, read_only=True)[sheet].iter_rows(values_only=True):
        m = re.match(r"\s*(\d{3,4})\b", str(r[0] or ""))
        if m and isinstance(r[col], (int, float)):
            out[m[1]] = r[col]
    return out


def total(name):
    out = {}
    with open(ROOT / "data/history" / name, newline="") as f:
        for r in csv.DictReader(f):
            if r["value"] and r["period"] in QUARTERS:
                out[r["code"]] = out.get(r["code"], 0) + float(r["value"])
    return out


def main(cube11, cube13):
    weekly, se, fulltime = column(cube11, "Table_1", 3), column(cube11, "Table_2", 3), column(cube13, "Table_1", 13)
    people, hours = total("abs_eq08_employment.csv"), total("abs_eq08_hours.csv")
    d = json.loads(PAY.read_text())
    pay = {**d["pay"], **d.get("group", {})}  # Group averages, as before any estimate.
    hourly = {c: weekly[c] * people[c] / hours[c] for c in pay if c in weekly and hours.get(c)}
    est = {}
    for c in hourly:
        group = [k for k in hourly if k[:3] == c[:3]]
        if c[:3] not in fulltime or len(group) < 2 or not se.get(c) or se[c] / weekly[c] > MAX_RSE:
            continue
        base = sum(hourly[k] * hours[k] for k in group) / sum(hours[k] for k in group)
        ratio = min(1 + LIMIT, max(1 - LIMIT, fulltime[c[:3]] * 52 * hourly[c] / base / pay[c]))
        est[c] = int(round(pay[c] * ratio, -2))
    d["group"] = {c: pay[c] for c in sorted(est)}
    d["pay"] = {c: est.get(c, pay[c]) for c in sorted(pay)}
    d["group_notes"] = "Occupations whose figure in pay is our estimate, with the published group average it replaced. Method: analysis/occupation_pay.py."
    keys = ["source", "url", "notes", "group_notes", "group", "pay"]
    PAY.write_text("{\n" + ",\n".join(f' "{k}": {json.dumps(d[k], ensure_ascii=False)}' for k in keys) + "\n}\n")
    print(len(est), "estimates;", sum(1 for c in est if abs(est[c] / pay[c] - 1) > LIMIT - 0.002), "at the limit; range", min(est.values()), max(est.values()))


if __name__ == "__main__":
    main(*sys.argv[1:3])
