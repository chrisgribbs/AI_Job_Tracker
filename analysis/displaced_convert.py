"""Convert Jobs and Skills Australia's displaced-worker spreadsheets to CSV.

Source: Recent trends for displaced workers in Australia (September 2026),
https://www.jobsandskills.gov.au/publications/recent-trends-displaced-workers-australia
Nothing is changed except the layout: names shortened, '-' (not cleared for
release by the ABS DataLab) left empty. Needs openpyxl.

    python -I analysis/displaced_convert.py PART2.xlsx PART3.xlsx
"""

import csv
import os
import sys

import openpyxl

OUT = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "data", "history")
COHORT = {"National Total": "all", "Male": "men", "Female": "women", "Australian born": "born_au",
          "Migrant from main English-speaking country": "migrant_english",
          "Migrant from non-main English-speaking country": "migrant_other"}


def rows(path, sheet, width):
    ws = openpyxl.load_workbook(path, read_only=True, data_only=True)[sheet]
    body = [r[:width] for r in ws.iter_rows(min_row=8, values_only=True)]
    return [["" if v == "-" else v for v in r] for r in body if r[0] is not None]


def write(name, head, body):
    with open(os.path.join(OUT, name), "w", newline="", encoding="utf-8") as fh:
        w = csv.writer(fh, lineterminator="\n")
        w.writerow(head)
        w.writerows(body)
    print(name, len(body))


def main(p2, p3):
    c = lambda x: COHORT[str(x).strip()]  # noqa: E731
    write("jsa_displaced_national.csv", ["year", "cohort", "displaced", "employed", "rate_pct"],
          [[r[0], c(r[1]), *r[2:]] for r in rows(p2, "Table 1", 5)])
    write("jsa_displaced_rates.csv",
          ["cohort", "code", "displaced_2015_16", "employed_2015_16", "displaced_2023_24", "employed_2023_24"],
          [[c(r[0]), r[1], r[3], r[4], r[6], r[7]] for r in rows(p2, "Table_2", 9)])
    head = ["reemployed_1y_pct", "earnings_1y_pct", "reemployed_3y_pct", "earnings_3y_pct"]
    write("jsa_displaced_outcomes_national.csv", ["year", "cohort", *head],
          [[r[0], c(r[1]), *r[2:]] for r in rows(p3, "Table 1", 6)])
    write("jsa_displaced_outcomes.csv", ["year", "cohort", "code", *head],
          [[r[0], c(r[1]), r[2], *r[4:]] for s in ("Table_2", "Table_3", "Table_4") for r in rows(p3, s, 8)])


if __name__ == "__main__":
    main(*sys.argv[1:3])
