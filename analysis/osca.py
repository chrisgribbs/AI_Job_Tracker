"""Map JSA exposure scores from ANZSCO v1.3 to OSCA 2024 unit groups.

Why. ABS Labour Force EQ08 (employment and hours by ANZSCO unit group)
ended in February 2026. After the 2026 Labour Force modernisation the ABS
codes occupation to OSCA 2024 v1.0: in the free Labour Force TableBuilder,
OSCA is available at 4-digit (unit group) level, quarterly from August 2016
to May 2026 and monthly from August 2026, while ANZSCO stops at February
2026. JSA's exposure scores are on ANZSCO v1.3 unit groups. To extend the
study past February 2026, each OSCA unit group needs an exposure score.

How.

1. `import` reads the ABS correspondence workbook (OSCA correspondence
   tables v2.xlsx, Table 1: ANZSCO v1.3 to OSCA 2024 v1.0, 6-digit
   occupations, with 'p' marking a partial match) and the OSCA structure
   workbook (Table 4, unit group titles), and writes tidy CSVs to
   data/classification/.

2. `map` builds a flow of 2021 employment from each ANZSCO unit group to
   each OSCA unit group, then scores each OSCA unit group by the
   employment-weighted mean of the exposure of the ANZSCO unit groups that
   feed it.

   The ABS correspondence says which occupations overlap, not how many
   people fall in each part. So the flow has two sources:

   - provisional (default): an ANZSCO unit group's 2021 employment is shared
     equally among its 6-digit occupations, and a 6-digit occupation with
     links to k OSCA occupations is shared equally among them;
   - empirical (--crosstab): employment counts from Labour Force
     TableBuilder with occupation coded both ways (ANZSCO 4-digit by OSCA
     4-digit, August 2016 to February 2026, when the ABS back-coded the same
     survey records to both). This replaces the equal-shares assumption with
     observed shares and is the version to use for any test.

   Each OSCA unit group is typed: one_to_one (fed by one ANZSCO unit group,
   which sends all its employment there), split (one source that also sends
   employment elsewhere), merged (several sources) or unscored (no source
   with a JSA score). The range of source exposures and the main source's
   share are kept, so a score built from very different parts can be seen.

    python -I analysis/osca.py import --corr "OSCA correspondence tables v2.xlsx" --structure "OSCA structure.xlsx"
    python -I analysis/osca.py map [--crosstab tablebuilder.csv]

Needs numpy, pandas (and openpyxl for `import`).
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import os
import sys

import numpy as np
import pandas as pd

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import gradient as g  # noqa: E402

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CLS = os.path.join(ROOT, "data", "classification")
CORR_CSV = os.path.join(CLS, "anzsco13_to_osca2024.csv")
UG_CSV = os.path.join(CLS, "osca2024_unit_groups.csv")
OUT_CSV = os.path.join(CLS, "osca2024_exposure.csv")
OUT_JSON = os.path.join(ROOT, "analysis", "results", "osca-mapping-v1.json")
EMP = os.path.join(ROOT, "data", "history", "abs_eq08_employment.csv")
EXPOSURE = os.path.join(ROOT, "data", "occupations.json")


# ------------------------------------------------------------------ import

def read_correspondence(path: str) -> pd.DataFrame:
    """ABS Table 1 (ANZSCO v1.3 to OSCA 2024 v1.0) as tidy rows."""
    df = pd.read_excel(path, sheet_name="Table 1", header=None, dtype=str).fillna("")
    rows, cur, cur_t = [], None, None
    for _, r in df.iterrows():
        a, at, o, p, ot = (str(x).strip() for x in r.iloc[:5])
        if a.isdigit() and len(a) == 6:
            cur, cur_t = a, at
        if cur and o.isdigit() and len(o) == 6:
            rows.append({"anzsco": cur, "anzsco_title": cur_t, "osca": o, "osca_title": ot, "partial": p == "p"})
    return pd.DataFrame(rows)


def read_unit_groups(path: str) -> pd.DataFrame:
    df = pd.read_excel(path, sheet_name="Table 4", header=None, dtype=str).fillna("")
    rows = []
    for _, r in df.iterrows():
        code, title = str(r.iloc[3]).strip(), str(r.iloc[4]).strip()
        if code.isdigit() and len(code) == 4:
            rows.append({"osca_ug": code, "title": title, "skill_levels": str(r.iloc[5]).strip()})
    return pd.DataFrame(rows)


def do_import(corr: str, structure: str):
    os.makedirs(CLS, exist_ok=True)
    c = read_correspondence(corr)
    u = read_unit_groups(structure)
    c.to_csv(CORR_CSV, index=False)
    u.to_csv(UG_CSV, index=False)
    print(f"{len(c)} correspondence rows, {c['anzsco'].nunique()} ANZSCO and {c['osca'].nunique()} OSCA occupations; {len(u)} OSCA unit groups")


# --------------------------------------------------------------------- map

def provisional_flow(corr: pd.DataFrame, emp: pd.Series) -> pd.DataFrame:
    """Employment flow (anzsco_ug, osca_ug, flow) under equal shares.

    emp: 2021 employment by ANZSCO unit group. Within a unit group each
    6-digit occupation gets an equal share; a 6-digit occupation's share is
    split equally across its OSCA links. Pure."""
    c = corr.copy()
    c["anzsco_ug"] = c["anzsco"].str[:4]
    c["osca_ug"] = c["osca"].str[:4]
    n_occ = c.groupby("anzsco_ug")["anzsco"].transform("nunique")
    k = c.groupby("anzsco")["osca"].transform("count")
    c["share"] = 1.0 / (n_occ * k)
    f = c.groupby(["anzsco_ug", "osca_ug"], as_index=False)["share"].sum()
    f["flow"] = f["share"] * f["anzsco_ug"].map(emp).fillna(0.0)
    return f[["anzsco_ug", "osca_ug", "share", "flow"]]


def empirical_flow(path: str) -> pd.DataFrame:
    """TableBuilder cross-tab: columns anzsco (4-digit), osca (4-digit), employed."""
    t = pd.read_csv(path, dtype={"anzsco": str, "osca": str})
    t = t[t["anzsco"].str.fullmatch(r"\d{4}") & t["osca"].str.fullmatch(r"\d{4}")]
    f = t.groupby(["anzsco", "osca"], as_index=False)["employed"].sum()
    f = f.rename(columns={"anzsco": "anzsco_ug", "osca": "osca_ug", "employed": "flow"})
    f["share"] = f["flow"] / f.groupby("anzsco_ug")["flow"].transform("sum")
    return f[f["flow"] > 0][["anzsco_ug", "osca_ug", "share", "flow"]]


def score(flow: pd.DataFrame, exposure: pd.DataFrame, units: pd.DataFrame | None = None) -> pd.DataFrame:
    """Exposure for each OSCA unit group from the flow. Pure.

    automation and augmentation are flow-weighted means over sources with a
    JSA score; type, n_sources, main_share and the source range describe
    how the score was built."""
    ex = exposure.set_index("code")[["automation", "augmentation"]]
    f = flow.join(ex, on="anzsco_ug")
    sends_all = flow.groupby("anzsco_ug")["osca_ug"].nunique() == 1
    out = []
    for o, grp in f.groupby("osca_ug"):
        scored = grp.dropna(subset=["automation"])
        w = scored["flow"].to_numpy(float)
        if not len(scored) or w.sum() <= 0:
            w = scored["share"].to_numpy(float)  # no employment weight: fall back to link shares
        n_src = grp["anzsco_ug"].nunique()
        if not len(scored) or w.sum() <= 0:
            kind = "unscored"
        elif n_src == 1:
            kind = "one_to_one" if bool(sends_all.get(grp["anzsco_ug"].iloc[0], False)) else "split"
        else:
            kind = "merged"
        row = {"osca_ug": o, "type": kind, "n_sources": int(n_src),
               "sources": ";".join(sorted(grp["anzsco_ug"].unique())),
               "employment_2021": float(grp["flow"].sum())}
        if kind != "unscored":
            row.update({
                "automation": float(np.average(scored["automation"], weights=w)),
                "augmentation": float(np.average(scored["augmentation"], weights=w)),
                "automation_min": float(scored["automation"].min()),
                "automation_max": float(scored["automation"].max()),
                "main_share": float(w.max() / w.sum()),
                "scored_share": float(scored["flow"].sum() / grp["flow"].sum()) if grp["flow"].sum() > 0 else np.nan,
            })
        out.append(row)
    s = pd.DataFrame(out)
    if units is not None:
        s = s.merge(units[["osca_ug", "title"]], on="osca_ug", how="left")
    return s


def summary(s: pd.DataFrame, flow: pd.DataFrame, exposure: pd.DataFrame) -> dict:
    tot = s["employment_2021"].sum()
    by = s.groupby("type").agg(unit_groups=("osca_ug", "count"), employment=("employment_2021", "sum"))
    scored = s[s["type"] != "unscored"]
    spread = (scored["automation_max"] - scored["automation_min"])
    return {
        "osca_unit_groups": int(len(s)),
        "by_type": {k: {"unit_groups": int(v["unit_groups"]), "employment_share": round(float(v["employment"] / tot), 4) if tot else None}
                    for k, v in by.iterrows()},
        "scored_employment_share": round(float(scored["employment_2021"].sum() / tot), 4) if tot else None,
        "wide_range_unit_groups": int((spread > 0.2).sum()),
        "wide_range_note": "OSCA unit groups whose ANZSCO sources differ in automation exposure by more than 0.2",
        "anzsco_scored_not_mapped": sorted(set(exposure["code"]) - set(flow["anzsco_ug"])),
    }


def do_map(crosstab: str | None):
    corr = pd.read_csv(CORR_CSV, dtype=str)
    units = pd.read_csv(UG_CSV, dtype=str)
    exposure = g.load_exposure(EXPOSURE)
    e = pd.read_csv(EMP, dtype={"code": str})
    emp = e[e["period"].str.startswith("2021")].groupby("code")["value"].mean()
    flow = empirical_flow(crosstab) if crosstab else provisional_flow(corr, emp)
    s = score(flow, exposure, units)
    s = s.sort_values("osca_ug")
    s["weights"] = "tablebuilder_dual_coded" if crosstab else "provisional_equal_shares"
    s.round(4).to_csv(OUT_CSV, index=False)
    R = {"date": dt.date.today().isoformat(), "weights": s["weights"].iloc[0],
         "crosstab": os.path.basename(crosstab) if crosstab else None,
         "sources": {"correspondence": "ABS, OSCA 2024 v1.0 correspondence tables v2, Table 1 (ANZSCO v1.3 to OSCA 2024 v1.0)",
                     "exposure": "JSA Generative AI capacity study, data/occupations.json",
                     "employment": "ABS EQ08, 2021 mean, data/history/abs_eq08_employment.csv"}} | summary(s, flow, exposure)
    with open(OUT_JSON, "w", encoding="utf-8") as fh:
        fh.write(json.dumps(R, indent=1) + "\n")
    print(json.dumps(R, indent=1))


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    i = sub.add_parser("import")
    i.add_argument("--corr", required=True)
    i.add_argument("--structure", required=True)
    m = sub.add_parser("map")
    m.add_argument("--crosstab", help="TableBuilder CSV: anzsco, osca, employed (both 4-digit)")
    a = ap.parse_args(argv)
    if a.cmd == "import":
        do_import(a.corr, a.structure)
    else:
        do_map(a.crosstab)


if __name__ == "__main__":
    main()
