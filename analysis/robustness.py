"""Checks added after the literature review (method 2.4, 21 December 2026).

These are not part of the fixed test plan (docs/PREREGISTRATION.md, commit
c6655ca). They are a dated amendment (PREREGISTRATION.md section 12) made
after reading the peer-reviewed literature (docs/LITERATURE-REVIEW.md).
Nothing here changes a verdict already published. The checks are:

1. Exposure bands instead of one slope. Model 1 estimates one coefficient on
   a continuous exposure score. Callaway, Goodman-Bacon and Sant'Anna (2026,
   AER) show that such a slope is a causal comparison across doses only under
   "strong" parallel trends. So each employment-weighted exposure quintile is
   compared with the least exposed quintile instead, with the same
   detrending, fixed effects, weights and wild cluster bootstrap. With no
   unexposed occupations, each band estimate is the band's effect minus the
   lowest band's effect under ordinary parallel trends; reading the bands as
   a dose-response curve still needs the stronger assumption. The check shows
   whether the gap rises steadily with exposure or sits in one band.

2. Sensitivity to broken parallel trends (Rambachan and Roth 2023, REStud;
   Roth 2022, AER: Insights). A pass-or-fail placebo has low power, so each
   event study is also read with the "relative magnitudes" bound: after the
   break, the exposure gap may drift from its path by up to M times the
   largest year-to-year drift seen before 2022, every year. The average
   post-break effect then has a robust 95% interval, widened by that
   worst-case drift, and a breakdown value: the smallest M at which the
   interval includes zero. This is a simple, conservative version of their
   method (a union of the usual interval and the worst-case bias, not their
   optimal fixed-length interval), so the intervals are wider than theirs.

3. The event-study average against the pooled estimate. The pooled Model 1
   compares the post-break years with all pre-break years; the event study
   compares them with the year before the break. A large difference means
   the gap opened before ChatGPT's release (30 November 2022).

    python -I analysis/robustness.py --out analysis/results/robustness-v1.json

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
import gradient as g  # noqa: E402
import hypotheses as hy  # noqa: E402

M_GRID = (0.0, 0.5, 1.0, 1.5, 2.0)


# ------------------------------------------------------------ 1. exposure bands

def add_bands(df: pd.DataFrame, dose: str = "automation", n: int = 5) -> list[str]:
    """Employment-weighted exposure quintiles (1 = least exposed). Adds 0/1
    columns B2..Bn to df and returns their names; band 1 is the comparison."""
    occ = df.groupby("code").agg(x=(dose, "first"), w=("weight", "first")).sort_values("x")
    cum = occ["w"].cumsum() / occ["w"].sum()
    band = np.minimum((cum.to_numpy() * n - 1e-9).astype(int) + 1, n)
    occ["band"] = band
    df["band"] = df["code"].map(occ["band"])
    names = []
    for b in range(2, n + 1):
        df[f"B{b}"] = (df["band"] == b).astype(float)
        names.append(f"B{b}")
    return names


def bands(p, ex, outcome, draws=999, dose="automation") -> dict:
    df = g.prepare(p, ex, dose, outcome)
    names = add_bands(df, dose)
    ests = g.pooled(df, terms=tuple(names), draws=draws)
    occ = df.groupby("code").agg(x=(dose, "first"), band=("band", "first"))
    ranges = occ.groupby("band")["x"].agg(["min", "max", "count"])
    out = {"comparison": "band 1 (least exposed fifth of employment)", "bands": []}
    for b in ranges.index:
        r = {"band": int(b), "exposure_min": round(float(ranges.loc[b, "min"]), 3),
             "exposure_max": round(float(ranges.loc[b, "max"]), 3), "occupations": int(ranges.loc[b, "count"])}
        if b > 1:
            e = asdict(ests[int(b) - 2])
            r.update({"beta": e["beta"], "se": e["se"], "p_boot": e["p_boot"], "ci95": e["ci95"]})
        out["bands"].append(r)
    betas = [0.0] + [asdict(e)["beta"] for e in ests]
    out["monotone_down"] = bool(all(b2 <= b1 for b1, b2 in zip(betas, betas[1:])))
    return out


# ------------------------------------------------- 2. event study with covariance

def event_study_cov(df: pd.DataFrame, reference=g.REFERENCE):
    """gradient.event_study, keeping the full clustered covariance."""
    ref = g.qnum(reference)
    rel = df["t"] - ref
    bins = np.where(rel == 0, np.nan, np.where(rel > 0, np.ceil(rel / 4), np.floor(rel / 4)))
    labels = sorted(set(b for b in bins if not np.isnan(b)))
    w = df["weight"].to_numpy(float)
    fe1, fe2 = df["occ_id"].to_numpy(), df["gq_id"].to_numpy()
    y = g.partial_out(df["ytil"].to_numpy(float), fe1, fe2, w)
    cols, names = [], []
    for b in labels:
        if b == -1:
            continue
        d = (bins == b).astype(float) * df["E"].to_numpy(float)
        if d.any():
            cols.append(g.partial_out(d, fe1, fe2, w))
            names.append(int(b))
    X = np.column_stack(cols)
    sw = np.sqrt(w)
    Xw, yw = X * sw[:, None], y * sw
    XtX_inv = np.linalg.pinv(Xw.T @ Xw)
    beta = XtX_inv @ Xw.T @ yw
    u = yw - Xw @ beta
    G = fe1.max() + 1
    S = np.zeros((G, X.shape[1]))
    np.add.at(S, fe1, Xw * u[:, None])
    n, k = X.shape
    c = G / (G - 1) * (n - 1) / max(n - k, 1)
    V = c * XtX_inv @ (S.T @ S) @ XtX_inv
    return np.array(names), beta, V


def relative_magnitudes(names, beta, V, grid=M_GRID) -> dict:
    """Rambachan-Roth style bound on the average post-break effect.

    delta(-1) = 0 by construction (the omitted year). The largest pre-break
    drift per year is the largest |change| between neighbouring pre-break
    years, divided by the years between them (COVID years are missing).
    After the break, year k may drift by up to M x that, every year, so by
    k x M x drift in year k; the average over post years by mean(k) x M x drift."""
    pre = sorted([(int(n), float(b)) for n, b in zip(names, beta) if n < 0] + [(-1, 0.0)])
    drift = max(abs(b2 - b1) / (n2 - n1) for (n1, b1), (n2, b2) in zip(pre, pre[1:]))
    post = names > 0
    a = post.astype(float) / post.sum()
    theta = float(a @ beta)
    se = float(np.sqrt(a @ V @ a))
    kbar = float(np.mean(names[post]))
    rows = []
    for m in grid:
        bias = m * drift * kbar
        rows.append({"M": m, "lo95": theta - 1.96 * se - bias, "hi95": theta + 1.96 * se + bias})
    lo, hi = theta - 1.96 * se, theta + 1.96 * se
    gap = 0.0 if lo <= 0 <= hi else min(abs(lo), abs(hi))
    return {"post_average": theta, "se": se, "ci95": (lo, hi), "pre_drift_per_year": drift,
            "post_years": [int(x) for x in names[post]], "intervals": rows,
            "breakdown_M": gap / (drift * kbar) if drift > 0 else None,
            "pre_years": [{"year_rel": n, "beta": b} for n, b in pre]}


def sensitivity(p, ex, outcome, sesoi, direction=-1, draws=999) -> dict:
    df = g.prepare(p, ex, "automation", outcome)
    pooled = asdict(g.pooled(df, draws=draws)[0])
    names, beta, V = event_study_cov(df)
    rm = relative_magnitudes(names, beta, V)
    rm["pooled"] = {"beta": pooled["beta"], "ci95": pooled["ci95"], "verdict": g.verdict(g.Estimate(**pooled), sesoi, direction)}
    rm["pre_break_level"] = float(np.mean([b for n, b in zip(names, beta) if n < -1]))
    return rm


# -------------------------------------------------------------------- run

def run(draws=999) -> dict:
    pu, xu = hy.panel("unit"), hy.exposure("unit")
    out = {"amendment": "PREREGISTRATION.md section 12 (21 December 2026)", "run_date": dt.date.today().isoformat(),
           "draws": draws, "seed": 20261220, "bands": {}, "sensitivity": {}}
    specs = {"H1 employment": ("log_emp", 0.01, -1), "H4 job ads": ("log_ads", 0.01, -1),
             "H5 hours per worker": ("log_hours_pc", 0.005, 0)}
    for k, (y, sesoi, d) in specs.items():
        out["bands"][k] = bands(pu, xu, y, draws=draws)
        out["sensitivity"][k] = sensitivity(pu, xu, y, sesoi, d, draws=draws)
    return out


def pc(x):
    return f"{100 * x:+.1f}%".replace("-", "\u2212")


def summary(R: dict) -> dict:
    s = {}
    for k, v in R["sensitivity"].items():
        b = R["bands"][k]["bands"]
        top = b[-1]
        s[k] = (f"Pooled {pc(v['pooled']['beta'])}; event-study average after the break {pc(v['post_average'])} "
                f"({pc(v['ci95'][0])} to {pc(v['ci95'][1])}) against the year before it; pre-2020 years sat "
                f"{pc(v['pre_break_level'])} above that year. Most exposed fifth against least exposed fifth: "
                f"{pc(top['beta'])} ({pc(top['ci95'][0])} to {pc(top['ci95'][1])}). Breakdown M: "
                + ("not applicable (the usual interval already includes zero)" if not v["breakdown_M"] else f"{v['breakdown_M']:.2f}") + ".")
    return s


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--out", default=os.path.join(hy.ROOT, "analysis", "results", "robustness-v1.json"))
    ap.add_argument("--draws", type=int, default=999)
    a = ap.parse_args(argv)
    R = run(a.draws)
    R["summary"] = summary(R)
    os.makedirs(os.path.dirname(a.out), exist_ok=True)
    with open(a.out, "w", encoding="utf-8") as fh:
        json.dump(R, fh, indent=1, default=float)
        fh.write("\n")
    print(json.dumps(R["summary"], indent=1, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
