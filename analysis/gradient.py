"""Exposure-gradient difference-in-differences for AI WorkWatch Australia.

This is the pre-registered Model 1 (docs/PREREGISTRATION.md), written so
that it can be frozen before any post-2022 occupation data is opened.

Design
------
Unit: occupation (ANZSCO or OSCA unit group) x quarter.

Step 1, per occupation, on the pre-period only (default 2014Q1-2019Q4):
    y_ot = a_o + l_o * t + d_o * cycle_t + e_ot
The fitted line is extrapolated to every quarter and subtracted, so each
occupation is compared with its own pre-COVID path and its own
sensitivity to the business cycle. The post-period never informs the trend.

Step 2, on the detrended outcome:
    y~_ot = alpha_o + gamma_(g,t) + beta * E_o * Post_t + u_ot
alpha_o is an occupation fixed effect, gamma a major-group x quarter fixed
effect (so occupations are compared only within their broad group), E_o
standardised exposure and Post_t = 1 from the break quarter (2022Q4).
COVID quarters (2020Q2-2021Q4) are dropped. Weights are fixed employment
shares. The event-study version replaces E*Post with E x year-bin dummies
relative to the reference quarter.

Inference: standard errors clustered by occupation, and a wild cluster
bootstrap (Rademacher weights, null imposed, 999 draws, fixed seed) for the
p-value and a symmetric 95% interval. 90% intervals are reported for the
equivalence test.

Verdicts follow the pre-registration: Supported if the 95% interval
excludes zero in the stated direction and the estimate reaches the smallest
effect worth detecting (SESOI); Rejected if the 90% interval lies inside
+/- SESOI; Inconclusive otherwise.

Additions from the comparison with JSA's "Our Gen AI Transition" (2025):
sub-major-group aggregation (main specification for H1, H3 and H5), a
two-sided verdict (H5), the H3 power check, the
entry-level moderator (H2b) and the JSA scenario check (S1).

Needs only numpy and pandas. Run `python -I analysis/gradient.py --help`.
"""

from __future__ import annotations

import argparse
import json
import math
import re
import sys
from dataclasses import dataclass, asdict

import numpy as np
import pandas as pd

COVID = ("2020Q2", "2021Q4")
BREAK = "2022Q4"
REFERENCE = "2022Q3"
TREND_WINDOW = ("2014Q1", "2019Q4")


# --------------------------------------------------------------------------
# Inputs
# --------------------------------------------------------------------------

def load_exposure(path: str) -> pd.DataFrame:
    """JSA exposure scores from data/occupations.json, one row per code.

    Scores are stored as text such as "0.33 (Medium)"; the number is kept.
    The major group is the first digit of the ANZSCO code.
    """
    with open(path, encoding="utf-8") as fh:
        occ = json.load(fh)["occupations"]
    rows = []
    for o in occ:
        def num(v):
            m = re.match(r"\s*([0-9.]+)", str(v or ""))
            return float(m.group(1)) if m else np.nan
        rows.append({
            "code": str(o["code"]),
            "major_group": str(o["code"])[0],
            "automation": num(o.get("automation_exposure")),
            "augmentation": num(o.get("augmentation_exposure")),
            "entry": entry_share(o.get("notes")),
            "jsa": jsa_group(str(o["code"])),
        })
    return pd.DataFrame(rows).dropna(subset=["automation"])


# JSA's CGE scenario 1 (Our Gen AI Transition, 2025, section 1.2): the five
# ANZSCO minor groups that lose most employment by 2050 against the baseline,
# and the five that gain most. S1 tests whether the losers have already
# fallen behind the gainers since 2022 Q4.
JSA_LOSERS = ("531", "542", "551", "225", "261")
JSA_GAINERS = ("811", "254", "132", "821", "431")


def jsa_group(code: str) -> float:
    """1 for a unit group in a JSA 'loser' minor group, 0 for a 'gainer', NaN otherwise."""
    if code[:3] in JSA_LOSERS:
        return 1.0
    if code[:3] in JSA_GAINERS:
        return 0.0
    return np.nan


def entry_share(notes) -> float:
    """JSA's entry-level share of an occupation's job ads, from the notes text
    ("Entry-level share of job ads: 13%"), as a fraction; NaN if absent."""
    m = re.search(r"Entry-level share of job ads:\s*([0-9.]+)%", str(notes or ""))
    return float(m.group(1)) / 100 if m else np.nan


def to_submajor(exposure: pd.DataFrame, weights: pd.Series) -> pd.DataFrame:
    """Exposure for ANZSCO sub-major groups (first two digits): each score is
    the mean of the unit groups' scores weighted by their pre-2020 employment.
    Unit groups without a weight count with the smallest observed weight."""
    ex = exposure.copy()
    ex["w"] = ex["code"].map(weights)
    ex["w"] = ex["w"].fillna(ex["w"].min() if ex["w"].notna().any() else 1.0)
    ex["sub"] = ex["code"].str[:2]
    rows = []
    for sub, g in ex.groupby("sub"):
        r = {"code": sub, "major_group": sub[0]}
        for c in ("automation", "augmentation", "entry"):
            ok = g[c].notna()
            r[c] = float(np.average(g.loc[ok, c], weights=g.loc[ok, "w"])) if ok.any() else np.nan
        r["jsa"] = np.nan  # S1 is defined on minor groups; it runs at unit-group level only.
        rows.append(r)
    return pd.DataFrame(rows)


def pre_weights(path: str, window=TREND_WINDOW) -> pd.Series:
    """Mean level per unit group over the pre-period only (2014Q1-2019Q4 by
    default), from a data/history file: the weights used to aggregate."""
    d = load_history(path, "v", log=False)
    t = quarter_index(d["quarter"])
    d = d[(t >= qnum(window[0])) & (t <= qnum(window[1]))]
    return d.groupby("code")["v"].mean()


def load_history(path: str, name: str = "y", log: bool = True, level: str = "unit") -> pd.DataFrame:
    """A data/history/*.csv file (code, period YYYY-MM, value) as a quarterly panel.

    ABS EQ08 periods are mid-quarter months; monthly series (JSA IVI) are
    averaged within the quarter. Zero or missing values are dropped before
    taking logs.
    """
    d = pd.read_csv(path, dtype={"code": str})
    d["quarter"] = pd.PeriodIndex(d["period"], freq="M").asfreq("Q").astype(str)
    d = d.groupby(["code", "quarter"], as_index=False)["value"].mean()
    if level == "submajor":
        # Sum the unit groups' levels within each sub-major group, quarter by
        # quarter, before taking logs. Only unit groups present in every
        # quarter are summed, so a group's level never jumps when one appears.
        n_q = d["quarter"].nunique()
        full = d.groupby("code")["quarter"].transform("nunique") == n_q
        d = d[full].assign(code=lambda x: x["code"].str[:2])
        d = d.groupby(["code", "quarter"], as_index=False)["value"].sum()
    d = d[d["value"] > 0]
    d[name] = np.log(d["value"]) if log else d["value"]
    return d[["code", "quarter", name]]


def noise_sd(panel: pd.DataFrame, outcome: str = "y", window=TREND_WINDOW) -> dict:
    """Quarterly SD of each occupation's outcome around its own linear trend,
    on the pre-period window only. This is the sigma the power check needs,
    and it never looks at data after the window."""
    lo, hi = qnum(window[0]), qnum(window[1])
    d = panel.copy()
    d["t"] = quarter_index(d["quarter"])
    d = d[(d["t"] >= lo) & (d["t"] <= hi)].dropna(subset=[outcome])
    sds = []
    for _, g in d.groupby("code"):
        if len(g) < 8:
            continue
        X = np.column_stack([np.ones(len(g)), g["t"] - lo])
        b, *_ = np.linalg.lstsq(X, g[outcome].to_numpy(float), rcond=None)
        sds.append(float(np.std(g[outcome].to_numpy(float) - X @ b, ddof=2)))
    q = np.quantile(sds, [0.1, 0.25, 0.5, 0.75, 0.9])
    return {"occupations": len(sds), "median": float(q[2]), "quantiles_10_25_50_75_90": [round(float(x), 4) for x in q]}


def quarter_index(q: pd.Series) -> pd.Series:
    """'2014Q1' -> integer quarter count."""
    p = pd.PeriodIndex(q.astype(str), freq="Q")
    return pd.Series(p.year * 4 + p.quarter - 1, index=q.index)


def qnum(label: str) -> int:
    p = pd.Period(label, freq="Q")
    return p.year * 4 + p.quarter - 1


def standardise(x: pd.Series, w: pd.Series | None = None) -> pd.Series:
    """Mean 0, SD 1 across occupations (employment-weighted if w given)."""
    if w is None:
        return (x - x.mean()) / x.std(ddof=0)
    w = w / w.sum()
    m = float((w * x).sum())
    sd = math.sqrt(float((w * (x - m) ** 2).sum()))
    return (x - m) / sd


# --------------------------------------------------------------------------
# Step 1: occupation's own pre-period path
# --------------------------------------------------------------------------

def detrend(panel: pd.DataFrame, outcome: str, window=TREND_WINDOW, cycle: str | None = "cycle") -> pd.Series:
    """Outcome minus each occupation's pre-period trend (and cycle response)."""
    lo, hi = qnum(window[0]), qnum(window[1])
    out = pd.Series(np.nan, index=panel.index)
    use_cycle = cycle is not None and cycle in panel.columns
    for code, g in panel.groupby("code"):
        pre = g[(g["t"] >= lo) & (g["t"] <= hi)].dropna(subset=[outcome])
        k = 3 if use_cycle else 2
        if len(pre) < k + 4:
            continue  # Too short a history to fit a trend: occupation dropped.
        cols = [np.ones(len(pre)), pre["t"].to_numpy(float) - lo]
        allc = [np.ones(len(g)), g["t"].to_numpy(float) - lo]
        if use_cycle:
            cols.append(pre[cycle].to_numpy(float))
            allc.append(g[cycle].to_numpy(float))
        coef, *_ = np.linalg.lstsq(np.column_stack(cols), pre[outcome].to_numpy(float), rcond=None)
        out.loc[g.index] = g[outcome].to_numpy(float) - np.column_stack(allc) @ coef
    return out


# --------------------------------------------------------------------------
# Step 2: two-way fixed effects by weighted alternating projections
# --------------------------------------------------------------------------

def partial_out(v: np.ndarray, fe1: np.ndarray, fe2: np.ndarray, w: np.ndarray, tol=1e-10, max_iter=500) -> np.ndarray:
    """Residual of v after weighted projection on two sets of fixed effects."""
    v = v.astype(float).copy()
    n1, n2 = fe1.max() + 1, fe2.max() + 1
    sw1 = np.bincount(fe1, weights=w, minlength=n1)
    sw2 = np.bincount(fe2, weights=w, minlength=n2)
    for _ in range(max_iter):
        m1 = np.bincount(fe1, weights=w * v, minlength=n1) / np.where(sw1 > 0, sw1, 1)
        v -= m1[fe1]
        m2 = np.bincount(fe2, weights=w * v, minlength=n2) / np.where(sw2 > 0, sw2, 1)
        v -= m2[fe2]
        if np.max(np.abs(m1)) < tol and np.max(np.abs(m2)) < tol:
            break
    return v


@dataclass
class Estimate:
    term: str
    beta: float
    se: float
    p_boot: float
    ci95: tuple
    ci90: tuple
    n_obs: int
    n_occ: int


def wls_cluster(X: np.ndarray, y: np.ndarray, w: np.ndarray, cl: np.ndarray):
    """Weighted least squares with occupation-clustered (CR1) covariance."""
    sw = np.sqrt(w)
    Xw, yw = X * sw[:, None], y * sw
    XtX_inv = np.linalg.pinv(Xw.T @ Xw)
    b = XtX_inv @ Xw.T @ yw
    u = yw - Xw @ b
    G = cl.max() + 1
    S = np.zeros((G, X.shape[1]))
    np.add.at(S, cl, Xw * u[:, None])
    n, k = X.shape
    c = G / (G - 1) * (n - 1) / max(n - k, 1)
    V = c * XtX_inv @ (S.T @ S) @ XtX_inv
    return b, np.sqrt(np.clip(np.diag(V), 0, None)), XtX_inv


def wild_cluster(X: np.ndarray, y: np.ndarray, w: np.ndarray, cl: np.ndarray, j: int, draws=999, seed=20261220):
    """Wild cluster bootstrap-t for coefficient j, null beta_j = 0 imposed."""
    rng = np.random.default_rng(seed)
    b, se, _ = wls_cluster(X, y, w, cl)
    t_obs = b[j] / se[j] if se[j] > 0 else np.inf
    Xr = np.delete(X, j, axis=1)
    if Xr.shape[1]:
        br, *_ = np.linalg.lstsq(Xr * np.sqrt(w)[:, None], y * np.sqrt(w), rcond=None)
        fit_r = Xr @ br
    else:
        fit_r = np.zeros_like(y)
    u_r = y - fit_r
    G = cl.max() + 1
    ts = np.empty(draws)
    for d in range(draws):
        s = rng.choice((-1.0, 1.0), size=G)[cl]
        bs, ses, _ = wls_cluster(X, fit_r + u_r * s, w, cl)
        ts[d] = bs[j] / ses[j] if ses[j] > 0 else 0.0
    p = float(np.mean(np.abs(ts) >= abs(t_obs)))
    q95 = float(np.quantile(np.abs(ts), 0.95))
    q90 = float(np.quantile(np.abs(ts), 0.90))
    return b[j], se[j], p, (b[j] - q95 * se[j], b[j] + q95 * se[j]), (b[j] - q90 * se[j], b[j] + q90 * se[j])


def prepare(panel: pd.DataFrame, exposure: pd.DataFrame, dose="automation", outcome="y",
            minus: str | None = None, window=TREND_WINDOW, end: str | None = None,
            group_fe: bool = True, moderator: str | None = None) -> pd.DataFrame:
    """Join exposure, detrend, drop COVID quarters, build FE indices.

    dose "jsa" (S1) is a 0/1 indicator and is not standardised; occupations
    outside the ten JSA groups drop out. group_fe=False uses quarter fixed
    effects instead of major-group x quarter, which S1 needs because JSA's
    losers and gainers sit mostly in different major groups. moderator adds
    a standardised occupation characteristic M, and the columns M and EM
    (E times M) for the H2b interaction."""
    df = panel.copy()
    df["code"] = df["code"].astype(str)
    df["t"] = quarter_index(df["quarter"])
    if end:
        df = df[df["t"] <= qnum(end)]
    keep = ["code", "major_group", dose] + (["augmentation"] if dose != "augmentation" else [])
    if moderator and moderator not in keep:
        keep.append(moderator)
    ex = exposure[keep].dropna(subset=[dose] + ([moderator] if moderator else [])).copy()
    df = df.merge(ex, on="code", how="inner", suffixes=("", "_x"))
    if "major_group" not in df.columns and "major_group_x" in df.columns:
        df["major_group"] = df["major_group_x"]
    if "weight" not in df.columns:
        df["weight"] = 1.0
    df["ytil"] = detrend(df, outcome, window)
    if minus:
        df["ytil"] = df["ytil"] - detrend(df, minus, window)
    c0, c1 = qnum(COVID[0]), qnum(COVID[1])
    df = df[~df["t"].between(c0, c1)].dropna(subset=["ytil"])
    occ_w = df.groupby("code")["weight"].first()
    raw = df.groupby("code")[dose].first()
    E = raw if dose == "jsa" else standardise(raw, occ_w)
    df["E"] = df["code"].map(E)
    if moderator:
        M = standardise(df.groupby("code")[moderator].first(), occ_w)
        df["M"] = df["code"].map(M)
        df["EM"] = df["E"] * df["M"]
    if "augmentation" in df.columns and dose != "augmentation":
        A = standardise(df.groupby("code")["augmentation"].first(), occ_w)
        df["A"] = df["code"].map(A)
    df["occ_id"] = pd.factorize(df["code"])[0]
    grp = df["major_group"].astype(str) + "_" if group_fe else ""
    df["gq_id"] = pd.factorize(grp + df["t"].astype(str))[0]
    return df.reset_index(drop=True)


def pooled(df: pd.DataFrame, break_q=BREAK, terms=("E",), draws=999) -> list[Estimate]:
    """Pooled post-break effect of one SD of exposure (and of any second dose)."""
    post = (df["t"] >= qnum(break_q)).to_numpy(float)
    w = df["weight"].to_numpy(float)
    fe1, fe2 = df["occ_id"].to_numpy(), df["gq_id"].to_numpy()
    y = partial_out(df["ytil"].to_numpy(float), fe1, fe2, w)
    X = np.column_stack([partial_out(df[t].to_numpy(float) * post, fe1, fe2, w) for t in terms])
    cl = fe1
    out = []
    for j, t in enumerate(terms):
        b, se, p, ci95, ci90 = wild_cluster(X, y, w, cl, j, draws=draws)
        out.append(Estimate(f"{t} x post", float(b), float(se), p, tuple(map(float, ci95)), tuple(map(float, ci90)), len(df), int(cl.max() + 1)))
    return out


def event_study(df: pd.DataFrame, reference=REFERENCE) -> pd.DataFrame:
    """Exposure effect by year relative to the reference quarter (clustered SEs)."""
    ref = qnum(reference)
    rel = (df["t"] - ref)
    bins = np.where(rel == 0, np.nan, np.where(rel > 0, np.ceil(rel / 4), np.floor(rel / 4)))
    labels = sorted(set(b for b in bins if not np.isnan(b)))
    w = df["weight"].to_numpy(float)
    fe1, fe2 = df["occ_id"].to_numpy(), df["gq_id"].to_numpy()
    y = partial_out(df["ytil"].to_numpy(float), fe1, fe2, w)
    cols, names = [], []
    for b in labels:
        if b == -1:
            continue  # Omitted: the year before the reference quarter.
        d = (bins == b).astype(float) * df["E"].to_numpy(float)
        if d.any():
            cols.append(partial_out(d, fe1, fe2, w))
            names.append(int(b))
    X = np.column_stack(cols)
    b, se, _ = wls_cluster(X, y, w, fe1)
    return pd.DataFrame({"year_rel": names, "beta": b, "se": se, "lo95": b - 1.96 * se, "hi95": b + 1.96 * se})


def verdict(est: Estimate, sesoi: float, direction: int = -1) -> str:
    """Supported, Rejected or Inconclusive, as fixed in the pre-registration.

    direction -1 or +1 tests one stated direction. direction 0 is two-sided
    (H5): Supported if the 95% interval excludes zero either way and the
    estimate reaches the SESOI in that direction; the sign is then read from
    the estimate."""
    lo, hi = est.ci95
    if direction == 0:
        excludes = hi < 0 or lo > 0
        reaches = abs(est.beta) >= sesoi
    else:
        excludes = hi < 0 if direction < 0 else lo > 0
        reaches = est.beta <= -sesoi if direction < 0 else est.beta >= sesoi
    if excludes and reaches:
        return "Supported"
    if -sesoi < est.ci90[0] and est.ci90[1] < sesoi:
        return "Rejected"
    return "Inconclusive"


# --------------------------------------------------------------------------
# Power: simulate the design on the real exposure scores
# --------------------------------------------------------------------------

def simulate_panel(exposure: pd.DataFrame, effect: float, sigma: float, rho=0.5, start="2014Q1", end="2026Q3",
                   seed=0, trend_sd=0.002, pretrend=0.0) -> pd.DataFrame:
    """A synthetic occupation x quarter panel with a known effect.

    Each occupation gets its own level and linear trend, AR(1) noise with SD
    sigma and persistence rho, a group x quarter shock, and from 2022Q4 a
    change of `effect` log points per SD of exposure. `pretrend` adds a
    violation of parallel trends (per SD per quarter) from 2020 onward, to
    check what the placebo and the robustness checks catch.
    """
    rng = np.random.default_rng(seed)
    qs = pd.period_range(start, end, freq="Q")
    ex = exposure.copy()
    E = standardise(ex["automation"])
    n, T = len(ex), len(qs)
    lvl = rng.normal(8, 1, n)
    tr = rng.normal(0.004, trend_sd, n)
    e = np.zeros((n, T))
    shocks = rng.normal(0, sigma, (n, T))
    for k in range(T):
        e[:, k] = (rho * e[:, k - 1] if k else 0) + shocks[:, k] * math.sqrt(1 - rho ** 2)
    groups = ex["major_group"].to_numpy()
    gshock = {g: rng.normal(0, sigma, T) for g in np.unique(groups)}
    t_idx = np.arange(T)
    post = np.array([p >= pd.Period(BREAK, freq="Q") for p in qs], float)
    drift = np.array([max(0, (p - pd.Period("2020Q1", freq="Q")).n) for p in qs], float)
    rows = []
    for i in range(n):
        y = lvl[i] + tr[i] * t_idx + e[i] + gshock[groups[i]] + effect * E.iloc[i] * post + pretrend * E.iloc[i] * drift
        rows.append(pd.DataFrame({"code": ex["code"].iloc[i], "quarter": qs.astype(str), "y": y}))
    return pd.concat(rows, ignore_index=True)


def power(exposure: pd.DataFrame, effect: float, sigma: float, sesoi: float, reps=200, rho=0.5, draws=199,
          both_doses: bool = False) -> dict:
    """Share of simulated runs giving each verdict, for one true effect.

    With both_doses (H3), the effect acts through automation only and both
    scores enter the model; the result gives the verdict shares for the
    automation term and for the augmentation term. H3 needs automation
    Supported and augmentation Rejected (inside +/- SESOI)."""
    def blank():
        return {"Supported": 0, "Rejected": 0, "Inconclusive": 0}
    counts, counts_a, both_ok = blank(), blank(), 0
    for r in range(reps):
        panel = simulate_panel(exposure, effect, sigma, rho=rho, seed=r)
        ests = pooled(prepare(panel, exposure), terms=("E", "A") if both_doses else ("E",), draws=draws)
        v = verdict(ests[0], sesoi)
        counts[v] += 1
        if both_doses:
            va = verdict(ests[1], sesoi, direction=0)
            counts_a[va] += 1
            both_ok += v == "Supported" and va == "Rejected"
    out = {k: v / reps for k, v in counts.items()}
    if both_doses:
        out = {"automation": out, "augmentation": {k: v / reps for k, v in counts_a.items()}, "H3_supported": both_ok / reps}
    return out


# --------------------------------------------------------------------------
# Command line
# --------------------------------------------------------------------------

def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    f = sub.add_parser("fit", help="Estimate Model 1 on a panel CSV (code, quarter, outcome columns, optional weight, cycle)")
    f.add_argument("--panel", required=True, help="Panel CSV (code, quarter, outcome columns), or a data/history/*.csv file with --history")
    f.add_argument("--history", action="store_true", help="Read --panel as a data/history file; the outcome is its log value")
    f.add_argument("--exposure", default="data/occupations.json")
    f.add_argument("--outcome", required=True)
    f.add_argument("--minus", help="Second outcome to subtract, for the H2 triple difference (e.g. young minus 35+)")
    f.add_argument("--dose", default="automation", choices=["automation", "augmentation"])
    f.add_argument("--both-doses", action="store_true", help="H3: automation and augmentation in one model")
    f.add_argument("--sesoi", type=float, default=0.01)
    f.add_argument("--placebo", action="store_true", help="H6: fake break 2018Q4, data to 2019Q4, trend window 2014Q1-2016Q4")
    f.add_argument("--below", type=float, help="H6 placebo group: only occupations with automation exposure below this (0.15)")
    f.add_argument("--level", default="unit", choices=["unit", "submajor"], help="unit groups, or sub-major groups (main specification for H1, H3, H5)")
    f.add_argument("--weights-from", default="data/history/abs_eq08_employment.csv", help="Pre-2020 employment used to weight exposure within sub-major groups")
    f.add_argument("--two-sided", action="store_true", help="H5: Supported in either direction")
    f.add_argument("--moderator", choices=["entry"], help="H2b: interact exposure x post with JSA's entry-level share of job ads")
    f.add_argument("--jsa-groups", action="store_true", help="S1: JSA's five scenario losers against its five gainers (unit groups), quarter fixed effects")
    f.add_argument("--draws", type=int, default=999)
    n = sub.add_parser("sigma", help="Pre-period noise of a data/history series (reads 2014Q1-2019Q4 only)")
    n.add_argument("--history", required=True)
    n.add_argument("--exposure", default="data/occupations.json")
    n.add_argument("--level", default="unit", choices=["unit", "submajor"])
    p = sub.add_parser("power", help="Simulated power on the real exposure scores")
    p.add_argument("--exposure", default="data/occupations.json")
    p.add_argument("--sigma", type=float, nargs="+", default=[0.02, 0.05, 0.10])
    p.add_argument("--effect", type=float, default=-0.01)
    p.add_argument("--sesoi", type=float, default=0.01)
    p.add_argument("--reps", type=int, default=100)
    p.add_argument("--both-doses", action="store_true", help="H3: effect through automation only; report both terms")
    p.add_argument("--level", default="unit", choices=["unit", "submajor"], help="Simulate on sub-major-group exposure")
    p.add_argument("--weights-from", default="data/history/abs_eq08_employment.csv")
    a = ap.parse_args(argv)
    ex = load_exposure(a.exposure)

    if getattr(a, "level", "unit") == "submajor":
        src = a.history if a.cmd == "sigma" else a.weights_from
        ex = to_submajor(ex, pre_weights(src))

    if a.cmd == "sigma":
        panel = load_history(a.history, level=a.level)
        panel = panel[quarter_index(panel["quarter"]) <= qnum(TREND_WINDOW[1])]
        panel = panel[panel["code"].isin(ex["code"])]  # Occupations with an exposure score only.
        print(json.dumps(noise_sd(panel), indent=1))
        return 0

    if a.cmd == "power":
        out = {}
        for s in a.sigma:
            out[str(s)] = {"true_effect": power(ex, a.effect, s, a.sesoi, reps=a.reps, both_doses=a.both_doses),
                           "no_effect": power(ex, 0.0, s, a.sesoi, reps=a.reps, both_doses=a.both_doses)}
        print(json.dumps(out, indent=1))
        return 0

    if a.level == "submajor" and a.jsa_groups:
        ap.error("--jsa-groups runs on unit groups only")
    panel = load_history(a.panel, a.outcome, level=a.level) if a.history else pd.read_csv(a.panel, dtype={"code": str})
    if a.below is not None:
        ex = ex[ex["automation"] < a.below]
    both = a.both_doses
    dose = "jsa" if a.jsa_groups else a.dose
    if a.placebo:
        df = prepare(panel, ex, dose, a.outcome, a.minus, window=("2014Q1", "2016Q4"), end="2019Q4",
                     group_fe=not a.jsa_groups, moderator=a.moderator)
        terms = ("E", "M", "EM") if a.moderator else ("E",)
        ests = pooled(df, break_q="2018Q4", terms=terms, draws=a.draws)
    else:
        df = prepare(panel, ex, dose, a.outcome, a.minus, group_fe=not a.jsa_groups, moderator=a.moderator)
        terms = ("E", "M", "EM") if a.moderator else (("E", "A") if both else ("E",))
        ests = pooled(df, terms=terms, draws=a.draws)
    # Augmentation in H3 is judged two-sided (no effect either way); H5 is two-sided when asked.
    res = {"estimates": [asdict(e) | {"verdict": verdict(e, a.sesoi, 0 if (a.two_sided or e.term == "A x post") else -1)}
                         for e in ests]}
    if not a.placebo:
        res["event_study"] = event_study(df).to_dict(orient="records")
    print(json.dumps(res, indent=1, default=float))
    return 0


if __name__ == "__main__":
    sys.exit(main())
