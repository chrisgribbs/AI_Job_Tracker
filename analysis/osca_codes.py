"""Builds plugin/ai-workwatch/data/osca.json from two ABS workbooks.

OSCA Category Descriptions.xlsx (titles, lead statements, main tasks) and
OSCA correspondence tables v2.xlsx, Table 1 (ANZSCO v1.3 to OSCA 2024 v1.0), from
https://www.abs.gov.au/statistics/classifications/osca-occupation-standard-classification-australia/2024-version-1-0/data-downloads

Run: python -I analysis/osca_codes.py <descriptions.xlsx> <correspondence.xlsx> <out.json>
"""
import collections
import json
import sys

import openpyxl


def rows(path, sheet):
    return list(openpyxl.load_workbook(path, read_only=True)[sheet].iter_rows(values_only=True))


def six(v):
    s = str(v if v is not None else "").strip()
    return s if len(s) == 6 and s.isdigit() else None


def text(v):
    return " ".join(str(v if v is not None else "").split())


def main(desc, corr, out):
    table = rows(desc, "Table 1")
    at = next(i for i, r in enumerate(table) if r[0] == "Identifier")
    head = {h: i for i, h in enumerate(table[at])}
    occ = {}
    for r in table[at + 1:]:
        code = six(r[head["Identifier"]])
        if code and code not in occ:
            tasks = [text(t) for t in str(r[head["Main Tasks"]] or "").split(";") if text(t)]
            occ[code] = [text(r[1]), text(r[head["Alternative Title"]]), text(r[head["Lead Statement"]]), tasks]

    groups, current = collections.defaultdict(list), None
    for r in rows(corr, "Table 1"):
        current = six(r[0]) or current
        found = [(six(v), i) for i, v in enumerate(r[1:], 1) if six(v)]
        if not current or not found:
            continue
        code, i = found[0]
        if code not in occ:
            occ[code] = [next(text(v) for v in r[i + 1:] if v and text(v) != "p"), "", "", []]
        if code not in groups[current[:4]]:
            groups[current[:4]].append(code)

    data = {
        "source": "Australian Bureau of Statistics, OSCA - Occupation Standard Classification for Australia, 2024, Version 1.0",
        "source_url": "https://www.abs.gov.au/statistics/classifications/osca-occupation-standard-classification-australia/2024-version-1-0",
        "version": "2024 v1.0",
        "notes": "occ: six-digit OSCA code to [title, alternative titles, lead statement, main tasks]. map: ANZSCO v1.3 unit group to every OSCA occupation that any of its occupations moved to, whole or in part.",
        "occ": dict(sorted(occ.items())),
        "map": {k: sorted(v) for k, v in sorted(groups.items())},
    }
    with open(out, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, separators=(",", ":"))
    print(len(occ), "OSCA occupations,", sum(1 for v in occ.values() if v[3]), "with main tasks,", len(groups), "ANZSCO groups")


if __name__ == "__main__":
    main(*sys.argv[1:4])
