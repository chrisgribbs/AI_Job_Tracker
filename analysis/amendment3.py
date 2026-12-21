"""Amendment 3 checks (docs/PREREGISTRATION.md section 13, 21 December 2026).

Dated amendment after an outside methodology review. Nothing here changes a
verdict in analysis/results/hypotheses-v1.json. It adds:

1. Reproduction. H1, H4 and H5 are re-run exactly as fixed (break 2022Q4)
   and compared with the published estimates.

2. Break timing. EQ08 maps each quarter to its mid-quarter month, so 2022Q4
   is the November 2022 survey, collected before ChatGPT's public release on
   30 November 2022; job ads for 2022Q4 average October to December. The
   same models are re-run with the break at 2023Q1, the first quarter wholly
   after the release. This is a sensitivity run, not a new main test.

3. Minimum detectable effects. For each fixed test, the true effect the test
   would detect with 80% power at the 5% level, from its own standard error:
   (1.96 + 0.84) x SE. For H6, the half-width of its 90% interval, which must
   fit inside +/- the smallest effect worth detecting (1%) for H6 to be
   Rejected and so for H1 to H5 to be treated as credible.

    python -I analysis/amendment3.py --out analysis/results/amendment3-v1.json

Needs numpy and pandas.
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import gradient as g  # noqa: E402
import hypotheses as hy  # noqa: E402

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PUBLISHED = os.path.join(ROOT, "analysis", "results", "hypotheses-v1.json")
Z_POWER = 1.96 + 0.84  # two-sided 5% test, 80% power

TESTS = {  # id: (outcome, key of the main estimate in hypotheses-v1.json)
    "H1": ("log_emp", "main"),
    "H4": ("log_ads", "ads"),
    "H5": ("log_hours_pc", "main"),
}


def published() -> dict:
    with open(PUBLISHED, encoding="utf-8") as f:
        R = json.load(f)
    return R["tests"]


def mde_table(tests: dict) -> dict:
    out = {}
    for k, t in tests.items():
        for term, e in t.items():
            if not isinstance(e, dict) or "ci95" not in e:
                continue
            se = e["se"]  # cluster-robust standard error of the published estimate
            row = {"se": round(se, 5), "mde80": round(Z_POWER * se, 5), "sesoi": e.get("sesoi")}
            if k == "H6":
                half = (e["ci90"][1] - e["ci90"][0]) / 2
                row["half_width90"] = round(half, 5)
                # Rejected needs the 90% interval inside +/- SESOI, which a
                # centred interval this wide cannot reach whatever the estimate.
                row["can_be_rejected"] = bool(half < e["sesoi"])
            out[f"{k}.{term}"] = row
    return out


def run(draws=999) -> dict:
    pu, xu = hy.panel("unit"), hy.exposure("unit")
    pub = published()
    out = {"reproduce": {}, "break_2023q1": {}}
    for k, (outcome, key) in TESTS.items():
        df = g.prepare(pu, xu, "automation", outcome)
        for label, brk in (("reproduce", g.BREAK), ("break_2023q1", "2023Q1")):
            e = g.pooled(df, break_q=brk, draws=draws)[0]
            row = {"break": brk, "beta": round(e.beta, 5), "se": round(e.se, 5),
                   "ci95": [round(float(x), 5) for x in e.ci95], "p_boot": round(e.p_boot, 4),
                   "n_obs": e.n_obs, "n_occ": e.n_occ}
            if label == "reproduce":
                p = pub[k][key]
                row["published_beta"] = round(p["beta"], 5)
                row["published_ci95"] = [round(x, 5) for x in p["ci95"]]
                row["matches"] = abs(p["beta"] - e.beta) < 1e-6 and all(
                    abs(a - b) < 1e-6 for a, b in zip(p["ci95"], e.ci95))
            out[label][k] = row
    out["mde"] = mde_table(pub)
    return out


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--draws", type=int, default=999)
    ap.add_argument("--out")
    a = ap.parse_args(argv)
    R = {"amendment": 3, "date": "2026-12-21", "run": dt.date.today().isoformat(), "draws": a.draws,
         "seed": 20261220, "units": "log points per SD of automation exposure"} | run(a.draws)
    s = json.dumps(R, indent=1, default=float)
    if a.out:
        with open(a.out, "w", encoding="utf-8") as f:
            f.write(s + "\n")
    print(s)


if __name__ == "__main__":
    main()
