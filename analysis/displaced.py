"""Redundancy by occupation against AI exposure (docs/PREREGISTRATION.md section 18).

Data: Jobs and Skills Australia, Recent trends for displaced workers in
Australia (September 2026), from ATO redundancy payments in PLIDA.

  R1  redundancy rate, 2015-16 against 2023-24. One year on each side, so no
      check of the earlier trend is possible: an association, never an effect.
  R2  share back in work a year later, by year of redundancy.
  R3  median change in real earnings a year later, by year of redundancy.

    python -I analysis/displaced.py selftest   # simulated outcomes only
    python -I analysis/displaced.py power      # simulated outcomes only
    python -I analysis/displaced.py run
    python -I analysis/displaced.py posthoc    # thought of after the results were seen

Needs numpy and pandas.
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import os
import sys
from dataclasses import asdict

import numpy as np
import pandas as pd

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import amendment4 as a4  # noqa: E402
import gradient as g  # noqa: E402
import hypotheses as hy  # noqa: E402
import robustness as rb  # noqa: E402

SEED = 20270102
RATE_SESOI = float(np.log(1.10))  # a 10% higher redundancy rate per SD of exposure
POINT_SESOI = 2.0                 # percentage points per SD
PRE = ["2015-16", "2016-17", "2017-18", "2018-19"]
POST = "2022-23"
OFFICE = set("12456")             # managers, professionals, service, clerical, sales


def scores() -> pd.DataFrame:
    """Exposure by unit group, standardised with 2021 employment weights."""
    ex = hy.exposure("unit")[["code", "major_group", "automation", "augmentation"]].copy()
    ex["weight"] = ex["code"].map(hy.weights_2021("unit"))
    ex["tolan"] = ex["code"].map(a4.tolan())
    ex = ex[ex["weight"] > 0].reset_index(drop=True)
    for c in ("automation", "augmentation", "tolan"):
        ok = ex[c].notna()
        ex.loc[ok, "z_" + c] = g.standardise(ex.loc[ok, c], ex.loc[ok, "weight"])
    return ex


# ------------------------------------------------------------------- R1

def rates(ex, cohort="all") -> pd.DataFrame:
    d = pd.read_csv(os.path.join(hy.H, "jsa_displaced_rates.csv"), dtype={"code": str})
    d = d[d["cohort"] == cohort].rename(columns={
        "displaced_2015_16": "c0", "employed_2015_16": "e0", "displaced_2023_24": "c1", "employed_2023_24": "e1"})
    return d.drop(columns="cohort").merge(ex, on="code")


def _logit(X, y, n, off, start=None):
    b = np.zeros(X.shape[1]) if start is None else start.copy()
    for _ in range(50):
        p = 1 / (1 + np.exp(-(off + X @ b)))
        W = n * p * (1 - p)
        step = np.linalg.solve(X.T @ (W[:, None] * X), X.T @ (y - n * p))
        b += step
        if np.abs(step).max() < 1e-9:
            break
    return b


def rate_fit(d, dose="automation", group_fe=True) -> g.Estimate:
    """Poisson with occupation and (major group x year) fixed effects and
    employment as the base, in its equivalent form: given an occupation's two
    counts, the share in the later year is a logit in the change in log
    employment (offset), major group and exposure. beta is the extra change in
    the log redundancy rate per SD. Jackknife over occupations for the error."""
    d = d.dropna(subset=["z_" + dose]).reset_index(drop=True)
    G = d["major_group"] if group_fe else pd.Series("all", index=d.index)
    X = np.column_stack([d["z_" + dose], pd.get_dummies(G).to_numpy(float)])
    y, n = d["c1"].to_numpy(float), (d["c0"] + d["c1"]).to_numpy(float)
    off = np.log(d["e1"] / d["e0"]).to_numpy(float)
    b = _logit(X, y, n, off)
    keep = np.ones(len(d), bool)
    jk = []
    for i in range(len(d)):
        keep[i] = False
        # A major group left empty would make the matrix singular: drop its column.
        cols = np.abs(X[keep]).sum(0) > 0
        jk.append(_logit(X[keep][:, cols], y[keep], n[keep], off[keep], b[cols])[0])
        keep[i] = True
    m = len(d)
    se = float(np.sqrt((m - 1) / m * np.sum((np.array(jk) - np.mean(jk)) ** 2)))
    return g.Estimate("exposure", float(b[0]), se, two_sided(b[0] / se), (b[0] - 1.96 * se, b[0] + 1.96 * se),
                      (b[0] - 1.645 * se, b[0] + 1.645 * se), 2 * m, m)


def two_sided(z) -> float:
    from math import erfc, sqrt
    return float(erfc(abs(z) / sqrt(2)))


def point_fit(d) -> g.Estimate:
    """The same comparison in percentage points, weighted by average employment."""
    d = d.reset_index(drop=True)
    y = (100 * (d["c1"] / d["e1"] - d["c0"] / d["e0"])).to_numpy(float)
    w = ((d["e0"] + d["e1"]) / 2).to_numpy(float)
    X = np.column_stack([d["z_automation"], pd.get_dummies(d["major_group"]).to_numpy(float)])
    b, se, p, c95, c90 = g.wild_cluster(X, y, w, np.arange(len(d)), 0, seed=SEED)
    return g.Estimate("exposure", float(b), float(se), p, tuple(map(float, c95)), tuple(map(float, c90)), len(d), len(d))


def fifth_table(d, ex) -> list:
    """Redundancy rate by fifth of 2021 employment, least exposed first. Plain counts, no model."""
    b = ex.copy()
    rb.add_bands(b)
    s = d.merge(b[["code", "band"]], on="code").groupby("band")[["c0", "e0", "c1", "e1"]].sum()
    return [{"band": int(k), "rate_2015_16": 100 * r.c0 / r.e0, "rate_2023_24": 100 * r.c1 / r.e1,
             "displaced_2023_24": int(r.c1)} for k, r in s.iterrows()]


def shuffle(d, reps=500) -> dict:
    rng = np.random.default_rng(SEED)
    G = pd.get_dummies(d["major_group"]).to_numpy(float)
    y, n = d["c1"].to_numpy(float), (d["c0"] + d["c1"]).to_numpy(float)
    off, z = np.log(d["e1"] / d["e0"]).to_numpy(float), d["z_automation"].to_numpy(float)
    f = lambda v: _logit(np.column_stack([v, G]), y, n, off)[0]  # noqa: E731
    real, idx = f(z), d.groupby("major_group").indices
    sims = []
    for _ in range(reps):
        v = z.copy()
        for i in idx.values():
            v[i] = z[rng.permutation(i)]
        sims.append(f(v))
    return {"reps": reps, "p_two_sided": float(np.mean(np.abs(sims) >= abs(real)))}


# -------------------------------------------------------------- R2 and R3

def outcomes(ex, cohort="all") -> pd.DataFrame:
    d = pd.read_csv(os.path.join(hy.H, "jsa_displaced_outcomes.csv"), dtype={"code": str})
    return d[d["cohort"] == cohort].merge(ex, on="code")


def panel_fit(d, y, years, post, draws=999, event=None) -> list:
    """Occupation and (major group x year) fixed effects, 2021 employment
    weights, errors clustered by occupation, wild cluster bootstrap."""
    d = d[d["year"].isin(years)].dropna(subset=[y]).copy()
    d["post"] = d["year"].isin(post).astype(float)
    both = d.groupby("code")["post"].agg(["min", "max"])
    d = d[d["code"].map((both["min"] == 0) & (both["max"] == 1))].reset_index(drop=True)
    o = pd.factorize(d["code"])[0]
    t = pd.factorize(d["major_group"] + d["year"])[0]
    w = d["weight"].to_numpy(float)
    z = d["z_automation"].to_numpy(float)
    cols = [z * d["post"].to_numpy()] if event is None else [z * (d["year"] == e).to_numpy(float) for e in event]
    X = np.column_stack([g.partial_out(c, o, t, w) for c in cols])
    Y = g.partial_out(d[y].to_numpy(float), o, t, w)
    out = []
    for j in range(X.shape[1]):
        b, se, p, c95, c90 = g.wild_cluster(X, Y, w, o, j, draws=draws, seed=SEED)
        out.append(g.Estimate("exposure x post" if event is None else event[j], float(b), float(se), p,
                              tuple(map(float, c95)), tuple(map(float, c90)), len(d), int(o.max() + 1)))
    return out


# ------------------------------------------------------------------ run

def pack(e, sesoi, direction):
    return asdict(e) | {"verdict": g.verdict(e, sesoi, direction), "sesoi": sesoi, "mde_80": 2.8 * e.se}


def run(draws=999) -> dict:
    ex = scores()
    d = rates(ex)
    R = {"plan": "PREREGISTRATION.md section 18", "run_date": dt.date.today().isoformat(), "seed": SEED}
    r1 = {"main": pack(rate_fit(d), RATE_SESOI, 1), "fifths": fifth_table(d, ex), "shuffle": shuffle(d)}
    r1["no major-group effects"] = asdict(rate_fit(d, group_fe=False))
    r1["30 or more redundancies both years"] = asdict(rate_fit(d[(d["c0"] >= 30) & (d["c1"] >= 30)]))
    r1["office, service and sales groups only"] = asdict(rate_fit(d[d["major_group"].isin(OFFICE)]))
    r1["percentage points"] = asdict(point_fit(d))
    r1["augmentation score"] = asdict(rate_fit(d, "augmentation"))
    r1["second index (Tolan)"] = asdict(rate_fit(d, "tolan"))
    for c in ("men", "women"):
        r1[c] = asdict(rate_fit(rates(ex, c)))
    r1["leave one major group out"] = {m: rate_fit(d[d["major_group"] != m]).beta for m in sorted(d["major_group"].unique())}
    R["R1"] = r1
    o = outcomes(ex)
    for k, y in (("R2", "reemployed_1y_pct"), ("R3", "earnings_1y_pct")):
        R[k] = {"main": pack(panel_fit(o, y, PRE + [POST], [POST], draws)[0], POINT_SESOI, -1),
                "placebo: 2018-19 against the three years before": asdict(panel_fit(o, y, PRE, ["2018-19"], draws)[0]),
                "by year, against 2018-19": [asdict(e) for e in panel_fit(
                    o, y, sorted(o["year"].unique()), [x for x in o["year"].unique() if x != "2018-19"], draws,
                    event=[x for x in sorted(o["year"].unique()) if x != "2018-19"])]}
    R["holm"] = hy.holm({k: R[k]["main"]["p_boot"] for k in ("R1", "R2", "R3")})
    return R


def posthoc() -> dict:
    """R1 by kind of professional. Chosen after seeing that R1 rests on major group 2: exploratory."""
    d = rates(scores())
    pro = d["major_group"] == "2"
    ict = d["code"].str[:2].eq("26") | d["code"].isin(["1351", "2232", "2252"])
    eng = d["code"].str[:3].eq("233") | d["code"].eq("2344")
    cuts = {"professionals only": pro, "without professionals": ~pro, "without ICT occupations": ~ict,
            "without engineers and geologists": ~eng, "without either": ~ict & ~eng}
    return {"status": "exploratory: added after the section 18 results were seen",
            "run_date": dt.date.today().isoformat()} | {k: asdict(rate_fit(d[m])) for k, m in cuts.items()}


# ------------------------------------------------- simulated outcomes only

def fake_rates(ex, rng, beta, sd):
    d = ex.copy()
    d["e0"], d["e1"] = d["weight"] * 0.75, d["weight"]
    r = 0.01 * np.exp(rng.normal(0, 0.6, len(d)))
    d["c0"] = rng.poisson(r * d["e0"])
    d["c1"] = rng.poisson(0.7 * r * np.exp(beta * d["z_automation"] + rng.normal(0, sd, len(d))) * d["e1"])
    return d[(d["c0"] >= 5) & (d["c1"] >= 5)].reset_index(drop=True)


def fake_panel(ex, rng, beta, sd):
    rows = []
    for c in ex["code"][rng.permutation(len(ex))[:180]]:
        e = ex[ex["code"] == c].iloc[0]
        a = rng.normal(73, 8)
        for y in PRE + [POST]:
            rows.append(e.to_dict() | {"year": y, "v": a + beta * e["z_automation"] * (y == POST) + rng.normal(0, sd)})
    return pd.DataFrame(rows)


def power(reps=100) -> list:
    ex, out = scores(), []
    for sd in (0.2, 0.4):
        for b in (0.0, RATE_SESOI, 2 * RATE_SESOI):
            rng = np.random.default_rng(SEED)
            es = [rate_fit(fake_rates(ex, rng, b, sd)) for _ in range(reps)]
            v = [g.verdict(e, RATE_SESOI, 1) for e in es]
            out.append({"test": "R1", "noise": sd, "true": round(b, 3), "mean": round(float(np.mean([e.beta for e in es])), 3),
                        "excludes_zero": float(np.mean([e.ci95[0] > 0 or e.ci95[1] < 0 for e in es]))}
                       | {k: v.count(k) / reps for k in ("Supported", "Rejected", "Inconclusive")})
            print(out[-1], flush=True)
    for sd in (4, 8):
        for b in (0.0, -2.0, -4.0):
            rng = np.random.default_rng(SEED)
            es = [panel_fit(fake_panel(ex, rng, b, sd), "v", PRE + [POST], [POST], 199)[0] for _ in range(reps // 2)]
            v = [g.verdict(e, POINT_SESOI, -1) for e in es]
            out.append({"test": "R2/R3", "noise": sd, "true": b, "mean": round(float(np.mean([e.beta for e in es])), 2),
                        "excludes_zero": float(np.mean([e.ci95[0] > 0 or e.ci95[1] < 0 for e in es]))}
                       | {k: v.count(k) / len(v) for k in ("Supported", "Rejected", "Inconclusive")})
            print(out[-1], flush=True)
    return out


def selftest() -> int:
    ex, rng, fails = scores(), np.random.default_rng(1), 0
    for b in (0.0, 0.3):
        e = rate_fit(fake_rates(ex, rng, b, 0.05))
        ok = abs(e.beta - b) < 3 * e.se and e.se < 0.05
        print("PASS" if ok else "FAIL", f"rate model recovers {b} (got {e.beta:.3f}, SE {e.se:.3f})")
        fails += not ok
    for b in (0.0, -6.0):
        e = panel_fit(fake_panel(ex, rng, b, 2), "v", PRE + [POST], [POST], 199)[0]
        ok = abs(e.beta - b) < 3 * e.se
        print("PASS" if ok else "FAIL", f"outcome model recovers {b} (got {e.beta:.2f}, SE {e.se:.2f})")
        fails += not ok
    return fails


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("what", choices=("selftest", "power", "run", "posthoc"))
    ap.add_argument("--out")
    a = ap.parse_args(argv)
    if a.what == "selftest":
        return 1 if selftest() else 0
    if a.what == "power":
        power()
        return 0
    R = posthoc() if a.what == "posthoc" else run()
    name = "displaced-posthoc-v1.json" if a.what == "posthoc" else "displaced-v1.json"
    with open(a.out or os.path.join(hy.ROOT, "analysis", "results", name), "w", encoding="utf-8") as fh:
        json.dump(R, fh, indent=1, default=float)
        fh.write("\n")
    print(json.dumps(R, indent=1, default=float))
    return 0


if __name__ == "__main__":
    sys.exit(main())
