"""Amendment 4 (docs/PREREGISTRATION.md section 15): three checks fixed on
23 December 2026, before any of them was run on real outcome data.

1. sdid    Synthetic difference-in-differences (Arkhangelsky et al. 2021, AER),
           most against least exposed fifth, as Kauhanen and Rouvinen did for
           Finland. A robustness check, with no verdict of its own.
2. index   H1, H4 and H5 again with a second, peer-reviewed exposure index
           (Tolan et al. 2021, JAIR, Table 8), mapped to ANZSCO.
3. lead    L1: do an occupation's job ads move before its employment? The test
           of whether job ads may be called a leading indicator here.

    python -I analysis/amendment4.py selftest   # simulated data only
    python -I analysis/amendment4.py run --out analysis/results/amendment4-v1.json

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
import backtest as bt  # noqa: E402
import gradient as g  # noqa: E402
import hypotheses as hy  # noqa: E402
import robustness as rb  # noqa: E402

SEED = 20261223
OUTCOMES = {"H1 employment": ("log_emp", 0.01, -1), "H4 job ads": ("log_ads", 0.01, -1),
            "H5 hours per worker": ("log_hours_pc", 0.005, 0)}
LEAD_SESOI = 0.05


# ------------------------------------------- 1. synthetic difference-in-differences

def simplex(v):
    """Euclidean projection onto the probability simplex."""
    u = np.sort(v)[::-1]
    c = np.cumsum(u) - 1
    k = np.nonzero(u - c / np.arange(1, len(v) + 1) > 0)[0][-1]
    return np.maximum(v - c[k] / (k + 1), 0)


def weights(A, b, ridge, iters=4000, tol=1e-10):
    """min ||a0 + A w - b||^2 / n + ridge ||w||^2, w on the simplex (FISTA)."""
    A, b = A - A.mean(0), b - b.mean()
    n, k = A.shape
    Q, q = A.T @ A / n + ridge * np.eye(k), A.T @ b / n
    step = 1 / max(np.linalg.eigvalsh(Q)[-1], 1e-12)
    w = z = np.full(k, 1 / k)
    t = 1.0
    for _ in range(iters):
        new = simplex(z - step * (Q @ z - q))
        t2 = (1 + np.sqrt(1 + 4 * t * t)) / 2
        z = new + (t - 1) / t2 * (new - w)
        done = np.max(np.abs(new - w)) < tol
        w, t = new, t2
        if done:
            break
    return w


def sdid(Y, treated, post):
    """Y units x periods. Returns the SDID and the plain DiD estimate."""
    C, T = Y[~treated], Y[treated]
    d = np.diff(C[:, ~post], axis=1)
    sig2 = d.var(ddof=1)
    ntr, tpost = T.shape[0], int(post.sum())
    pre_c, pre_t = C[:, ~post], T[:, ~post].mean(0)
    om = weights(pre_c.T, pre_t, np.sqrt(ntr * tpost) * sig2)
    la = weights(pre_c, C[:, post].mean(1), 1e-6 * sig2)
    diff = lambda row: row[post].mean() - la @ row[~post]  # noqa: E731
    tau = diff(T.mean(0)) - diff(om @ C)
    did = (T[:, post].mean() - T[:, ~post].mean()) - (C[:, post].mean() - C[:, ~post].mean())
    return float(tau), float(did), om, la


def sdid_ci(Y, treated, post, draws, seed=SEED):
    """Occupations resampled with replacement (Arkhangelsky et al., algorithm 2)."""
    tau, did, om, la = sdid(Y, treated, post)
    rng = np.random.default_rng(seed)
    out = []
    while len(out) < draws:
        i = rng.integers(0, len(Y), len(Y))
        if 1 < treated[i].sum() < len(Y) - 1:
            out.append(sdid(Y[i], treated[i], post)[0])
    se = float(np.std(out, ddof=1))
    return {"sdid": tau, "se": se, "ci95": (tau - 1.96 * se, tau + 1.96 * se), "did_unweighted": did,
            "treated": int(treated.sum()), "controls": int((~treated).sum()),
            "controls_with_weight": int((om > 0.001).sum()), "largest_control_weight": float(om.max()),
            "pre_quarters_with_weight": int((la > 0.001).sum())}


def fifths(ex, w):
    """Occupations in the least (0) and most (1) exposed fifth of 2021 employment."""
    d = ex[["code", "automation"]].assign(weight=ex["code"].map(w)).dropna()
    rb.add_bands(d)
    return d.set_index("code")["band"].map({1: 0.0, 5: 1.0}).dropna()


def balanced(p, y, band, first=None, last=None):
    d = p[p["code"].isin(band.index)][["code", "quarter", y]].dropna()
    t = g.quarter_index(d["quarter"])
    keep = ~t.between(g.qnum(g.COVID[0]), g.qnum(g.COVID[1]))
    if first:
        keep &= t >= g.qnum(first)
    if last:
        keep &= t <= g.qnum(last)
    W = d[keep].assign(t=t[keep]).pivot(index="code", columns="t", values=y).dropna()
    return W.to_numpy(float), W.columns.to_numpy(), W.index.map(band).to_numpy() == 1.0


def gap_path(Y, treated, t, om, la, post):
    """Yearly mean of the weighted gap, against the weighted pre-break quarters.
    NOT in the plan: added after the estimates were seen, to show when the gap
    opened. Reported as exploratory (section 15.6)."""
    gap = Y[treated].mean(0) - om @ Y[~treated]
    gap = gap - la @ gap[~post]
    q = [str(pd.Period(year=int(x) // 4, quarter=int(x) % 4 + 1, freq="Q")) for x in t]
    d = pd.Series(gap, index=[x[:4] for x in q])
    d.index = [f"{y} before break" if y == "2022" and i < len(post) and not post[i] else y for i, y in enumerate(d.index)]
    return {"yearly_gap": {k: float(v) for k, v in d.groupby(level=0, sort=False).mean().items()},
            "pre_quarter_weights": {k: round(float(v), 3) for k, v in zip(np.array(q)[~post], la) if v > 0.001}}


def run_sdid(pu, xu, draws):
    w = pu.groupby("code")["weight"].first()
    band = fifths(xu, w)
    out = {"comparison": "most against least automation-exposed fifth of 2021 employment, occupations equally weighted"}
    for k, (y, *_ ) in OUTCOMES.items():
        Y, t, tr = balanced(pu, y, band)
        post = t >= g.qnum(g.BREAK)
        out[k] = sdid_ci(Y, tr, post, draws)
        out[k]["exploratory_path"] = gap_path(Y, tr, t, *sdid(Y, tr, post)[2:], post)
    Y, t, tr = balanced(pu, "log_emp", band, last="2019Q4")
    out["fake break 2018Q4, employment"] = sdid_ci(Y, tr, t >= g.qnum("2018Q4"), draws)
    long = bt.ads_panel_long()
    fakes = []
    for b in bt.ADS_BREAKS:
        q = pd.Period(b, freq="Q")
        Y, t, tr = balanced(long, "log_ads", band, first=str(q - 24), last=str(q + 11))
        fakes.append({"fake_break": b, "sdid": sdid(Y, tr, t >= g.qnum(b))[0]})
    out["fake breaks, job ads"] = fakes
    return out


# ------------------------------------------------------------ 2. second index

def tolan():
    """Tolan et al. exposure percentile by ANZSCO unit group: the mean over a
    unit group's 6-digit occupations of the mean score of their linked ISCO-08
    minor groups (ABS correspondence, ANZSCO 2022 Table 4)."""
    s = pd.read_csv(os.path.join(hy.H, "tolan_2021_ai_exposure.csv"), dtype={"isco08_3": str})
    m = pd.read_csv(os.path.join(hy.H, "anzsco2022_isco08.csv"), dtype=str)
    m["x"] = m["isco08_4"].str[:3].map(s.set_index("isco08_3")["ai_pct"])
    six = m.dropna(subset=["x"]).groupby("anzsco2022_6")["x"].mean()
    return six.groupby(six.index.str[:4]).mean()


def run_index(pu, xu, draws):
    ex = xu.copy()
    ex["tolan"] = ex["code"].map(tolan())
    both = ex.dropna(subset=["tolan"])
    out = {"occupations_mapped": len(both), "unmapped": sorted(set(ex["code"]) - set(both["code"])),
           "rank_correlation_with_jsa_automation": float(both["tolan"].rank().corr(both["automation"].rank())),
           "rank_correlation_with_jsa_augmentation": float(both["tolan"].rank().corr(both["augmentation"].rank()))}
    for k, (y, sesoi, d) in OUTCOMES.items():
        r = {}
        for dose in ("tolan", "automation"):  # JSA again, on the same occupations.
            df = g.prepare(pu, both, dose, y)
            e = g.pooled(df, draws=draws)[0]
            rm = rb.relative_magnitudes(*rb.event_study_cov(df))
            r[dose] = asdict(e) | {"verdict": g.verdict(e, sesoi, d), "event_study_average": rm["post_average"],
                                   "event_study_ci95": rm["ci95"]}
        out[k] = r
    return out


# --------------------------------------------------------------- 3. lead test

def lead_frame(p, lead, lag, h, back=4):
    """One row per occupation and quarter t: the outcome's change from t to t+h,
    and both series' changes from t-4 to t. No window may touch COVID quarters."""
    d = p[["code", "quarter", "weight", lead, lag]].dropna().copy()
    d["t"] = g.quarter_index(d["quarter"])
    s = {c: d.set_index(["code", "t"])[c] for c in (lead, lag)}
    at = lambda c, k: s[c].reindex(pd.MultiIndex.from_arrays([d["code"], d["t"] + k])).to_numpy()  # noqa: E731
    d["y"] = at(lag, h) - d[lag]
    d["x"] = d[lead] - at(lead, -back)
    d["own"] = d[lag] - at(lag, -back)
    c0, c1 = g.qnum(g.COVID[0]), g.qnum(g.COVID[1])
    clear = (d["t"] + h < c0) | (d["t"] - back > c1)
    d = d[clear].dropna(subset=["y", "x", "own"])
    d["cl"] = pd.factorize(d["code"])[0]
    d["gq"] = pd.factorize(d["code"].str[0] + "_" + d["t"].astype(str))[0]
    return d.reset_index(drop=True)


def within(d, c):
    w = d["weight"].to_numpy(float)
    v = d[c].to_numpy(float)
    return v - (np.bincount(d["gq"], weights=w * v) / np.bincount(d["gq"], weights=w))[d["gq"]]


def lead_fit(d, draws):
    X = np.column_stack([within(d, "x"), within(d, "own")])
    b, se, p, c95, c90 = g.wild_cluster(X, within(d, "y"), d["weight"].to_numpy(float), d["cl"].to_numpy(), 0, draws=draws)
    return g.Estimate("past change", float(b), float(se), p, tuple(map(float, c95)), tuple(map(float, c90)), len(d), int(d["cl"].max() + 1))


def out_of_sample(p, lead, lag, h=4):
    """Fit before COVID, predict after it, with and without the lead series."""
    d = lead_frame(p, lead, lag, h)
    a, b = (s.assign(gq=pd.factorize(s["gq"])[0]) for s in (d[d["t"] + h < g.qnum(g.COVID[0])], d[d["t"] - 4 > g.qnum(g.COVID[1])]))
    err = {}
    for k, cols in (("own history only", ["own"]), ("with job ads", ["own", "x"])):
        sw = np.sqrt(a["weight"].to_numpy(float))
        Xa = np.column_stack([within(a, c) for c in cols])
        beta, *_ = np.linalg.lstsq(Xa * sw[:, None], within(a, "y") * sw, rcond=None)
        e = within(b, "y") - np.column_stack([within(b, c) for c in cols]) @ beta
        err[k] = float(np.sqrt(np.average(e ** 2, weights=b["weight"])))
    return err | {"rmse_ratio": err["with job ads"] / err["own history only"], "forecasts": len(b)}


def run_lead(pu, draws):
    out = {"smallest_effect": LEAD_SESOI, "by_horizon": {}}
    for h in (1, 2, 3, 4):
        e = lead_fit(lead_frame(pu, "log_ads", "log_emp", h), draws)
        out["by_horizon"][h] = asdict(e) | {"verdict": g.verdict(e, LEAD_SESOI, 1)}
    out["main"] = out["by_horizon"][4]
    d = lead_frame(pu, "log_ads", "log_emp", 4)
    for k, m in (("before COVID", d["t"] < g.qnum(g.COVID[0])), ("after COVID", d["t"] > g.qnum(g.COVID[1]))):
        s = d[m].reset_index(drop=True)
        s["cl"], s["gq"] = pd.factorize(s["cl"])[0], pd.factorize(s["gq"])[0]
        out[k] = asdict(lead_fit(s, draws))
    out["reverse: employment before job ads"] = asdict(lead_fit(lead_frame(pu, "log_emp", "log_ads", 4), draws))
    out["out_of_sample"] = out_of_sample(pu, "log_ads", "log_emp")
    return out


# ---------------------------------------------------------------- self-test

def selftest() -> int:
    """Planted effects only. Uses the real exposure scores, never the outcomes."""
    fails = 0

    def ok(c, m):
        nonlocal fails
        print(("PASS " if c else "FAIL ") + m)
        fails += not c

    rng = np.random.default_rng(1)
    n, T = 120, 40
    tr, post = np.arange(n) < 40, np.arange(T) >= 28
    f = np.cumsum(rng.normal(0, 0.02, T))
    # Half the controls share the treated group's steeper loading on a common factor.
    load = np.where(tr | (np.arange(n) > 90), 2.0, 0.5)
    Y0 = rng.normal(8, 1, n)[:, None] + load[:, None] * (f + 0.004 * np.arange(T)) + rng.normal(0, 0.02, (n, T))
    for eff in (0.0, -0.05):
        r = sdid_ci(Y0 + eff * np.outer(tr, post), tr, post, 60)
        ok(abs(r["sdid"] - eff) < 0.02, f"SDID recovers {eff} despite unequal trends (got {r['sdid']:.3f}; plain DiD {r['did_unweighted']:.3f})")
    w = weights(rng.normal(size=(30, 5)), rng.normal(size=30), 0.01)
    ok(abs(w.sum() - 1) < 1e-9 and (w >= 0).all(), "weights lie on the simplex")

    x = tolan()
    ex = hy.exposure("unit")
    ok(ex["code"].isin(x.index).mean() > 0.95, f"second index covers {ex['code'].isin(x.index).mean():.0%} of occupations")
    ok(x["2613"] > 0.9 and x["8112"] < 0.2, "programmers score high and commercial cleaners low on the second index")

    qs = [str(q) for q in pd.period_range("2014Q1", "2026Q1", freq="Q")]
    for theta in (0.0, 0.2):
        rows = []
        for i, c in enumerate(ex["code"][:200]):
            a = np.cumsum(rng.normal(0, 0.05, len(qs)))
            e = np.cumsum(rng.normal(0, 0.01, len(qs)))
            e[4:] += theta * a[:-4]
            rows += [{"code": c, "quarter": q, "log_ads": a[j], "log_emp": e[j], "weight": 1.0} for j, q in enumerate(qs)]
        p = pd.DataFrame(rows)
        est = lead_fit(lead_frame(p, "log_ads", "log_emp", 4), 199)
        ok(abs(est.beta - theta) < 0.03, f"lead test recovers {theta} (got {est.beta:.3f})")
        ok((g.verdict(est, LEAD_SESOI, 1) == "Supported") == (theta > 0), f"verdict is right at {theta}")
        r = out_of_sample(p, "log_ads", "log_emp")["rmse_ratio"]
        ok(r < 0.95 if theta else r < 1.02, f"out-of-sample error ratio {r:.2f} at {theta}")
    d = lead_frame(p, "log_ads", "log_emp", 4)
    c0, c1 = g.qnum(g.COVID[0]), g.qnum(g.COVID[1])
    ok(((d["t"] + 4 < c0) | (d["t"] - 4 > c1)).all(), "no lead window touches a COVID quarter")
    return fails


def run(draws, boots):
    pu, xu = hy.panel("unit"), hy.exposure("unit")
    return {"amendment": "PREREGISTRATION.md section 15 (23 December 2026)", "run_date": dt.date.today().isoformat(),
            "draws": draws, "sdid_bootstrap": boots, "seeds": {"wild": 20261220, "sdid": SEED},
            "sdid": run_sdid(pu, xu, boots), "second_index": run_index(pu, xu, draws), "lead": run_lead(pu, draws)}


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("what", choices=("selftest", "run"))
    ap.add_argument("--out", default=os.path.join(hy.ROOT, "analysis", "results", "amendment4-v1.json"))
    ap.add_argument("--draws", type=int, default=999)
    ap.add_argument("--boots", type=int, default=500)
    a = ap.parse_args(argv)
    if a.what == "selftest":
        return 1 if selftest() else 0
    R = run(a.draws, a.boots)
    with open(a.out, "w", encoding="utf-8") as fh:
        json.dump(R, fh, indent=1, default=float)
        fh.write("\n")
    print(json.dumps(R, indent=1, default=float))
    return 0


if __name__ == "__main__":
    sys.exit(main())
