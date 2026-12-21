"""H8: does the exposure gap widen as frontier AI capability grows?

Fixed test plan: docs/PREREGISTRATION.md section 14 (amendment of
21 December 2026). This file was written, and committed, before the test
was run on the real outcome data.

Model 1 (gradient.py) switches AI on in one step at 2022 Q4:

    y~_ot = alpha_o + gamma_(g,t) + beta * E_o * Post_t + u_ot

H8 adds a dose that grows with capability:

    y~_ot = alpha_o + gamma_(g,t) + beta_s * E_o * Post_t + beta_c * E_o * R_t + u_ot

R_t is the number of doublings of the frontier METR 50% time horizon since
the start of 2022 Q4 (analysis/capability.py), zero before the break:

    R_t = Post_t * (C_t - C_2022Q4),  C_t = log2(frontier horizon, minutes)

beta_c is the extra change, per SD of automation exposure, for each
doubling of what the best available model can do on its own. The step term
beta_s absorbs any one-off shift at the break (including the 2019-2022 level
shift found in PREREGISTRATION.md section 12), so beta_c is identified only
from how the gap moves within the post-break years, in step with
capability. Everything else (detrending on 2014-2019 with the cycle term,
COVID quarters dropped, occupation and major-group x quarter fixed effects,
2021 employment weights, wild cluster bootstrap, 999 draws, seed 20261220)
is exactly as in Model 1.

Checks, all fixed in section 14:
  - S2 horse race: add a linear time ramp E x years since the break. If the
    gap only widens steadily with time, the time ramp takes the effect; if it
    follows capability's uneven path (flat mid-2023 to mid-2024, then steep),
    the capability ramp keeps it.
  - Ramp only (no step term), lags of 1 to 4 quarters, the v1.0-only METR
    series, and job ads to 2026 Q4 with the frontier held at its last
    measured value.
  - Rules from section 11: job ads against the placebo spread (the same
    capability path placed at pre-AI fake breaks), shuffled exposure (500
    shuffles within major group, seed 20261221), two-year minimum.

    python -I analysis/h8.py run --out analysis/results/h8-v1.json
    python -I analysis/h8.py power

Needs numpy and pandas.
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import math
import os
import sys
from dataclasses import asdict

import numpy as np
import pandas as pd

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import gradient as g  # noqa: E402
import capability as cap  # noqa: E402

END = "2026Q1"            # Last quarter whose frontier rests on measured models only.
SESOI = 0.0025            # Per SD of exposure per doubling: 1% for every four doublings.
LAGS = (1, 2, 3, 4)
SPEC = {"section": "PREREGISTRATION.md section 14", "date": "2026-12-21"}


# ---------------------------------------------------------------- the dose

def ramp_series(quarters, suite: str = "spliced", lag: int = 0, hold_after: str | None = None,
                h: pd.DataFrame | None = None, break_q: str = g.BREAK, shift: int = 0) -> pd.Series:
    """R_t for each quarter label: doublings of the frontier since the break.

    lag k uses the frontier k quarters earlier. shift places the real path
    at a different break (placebos): quarter t gets the value of quarter
    t + shift. hold_after keeps the frontier at its value in that quarter for
    later quarters (used for job ads past END)."""
    qs = list(quarters)
    lo = pd.Period(min(qs), freq="Q") + shift - lag - 1
    hi = pd.Period(max(qs), freq="Q") + shift
    labels = [str(p) for p in pd.period_range(min(lo, pd.Period(break_q, freq="Q") + shift - 1), hi, freq="Q")]
    C = cap.frontier(labels, h, suite)
    if hold_after:
        last = C[hold_after]
        C[[q for q in C.index if pd.Period(q, freq="Q") > pd.Period(hold_after, freq="Q")]] = last
    ref = C[str(pd.Period(break_q, freq="Q") + shift)]
    out = {}
    b = g.qnum(break_q)
    for q in qs:
        if g.qnum(q) < b:
            out[q] = 0.0
            continue
        src = str(pd.Period(q, freq="Q") + shift - lag)
        out[q] = max(float(C[src] - ref), 0.0) if not math.isnan(C[src]) else float("nan")
    return pd.Series(out)


ECI_BASE = "2023Q2"  # First quarter with an ECI frontier (GPT-4, March 2023); see section 14.7.


def eci_ramp(quarters) -> pd.Series:
    """Section 14.5 item 8, as built in section 14.7: ECI frontier points above
    its value at the start of 2023 Q2, per 10 points, zero before. Epoch's file
    has no model released before February 2023, so the GPT-3.5 to GPT-4 jump
    is not in this ramp."""
    qs = list(quarters)
    C = cap.eci_frontier(qs + [ECI_BASE])
    ref = C[ECI_BASE]
    return pd.Series({q: (max(float(C[q]) - ref, 0.0) / 10 if g.qnum(q) >= g.qnum(ECI_BASE) else 0.0) for q in qs})


def add_terms(df: pd.DataFrame, R: pd.Series, break_q: str = g.BREAK) -> pd.DataFrame:
    """Columns ER (E x R_t) and ET (E x years since the break), zero before it.

    gradient.pooled multiplies every term by Post_t; both are already zero
    before the break, so that changes nothing."""
    df = df.copy()
    df["R"] = df["quarter"].map(R).astype(float)
    df["ER"] = df["E"] * df["R"]
    yrs = np.maximum(df["t"] - g.qnum(break_q), 0) / 4.0
    df["ET"] = df["E"] * yrs
    return df


def estimate(df: pd.DataFrame, terms, draws: int, break_q: str = g.BREAK, sesoi: float = SESOI) -> dict:
    ests = g.pooled(df, break_q=break_q, terms=tuple(terms), draws=draws)
    out = {}
    for e in ests:
        k = e.term.split(" ")[0]
        d = asdict(e)
        if k == "ER":
            d["verdict"] = g.verdict(e, sesoi, -1)
            d["sesoi"] = sesoi
        out[k] = d
    return out


def shuffled(df: pd.DataFrame, terms, reps: int = 500, seed: int = 20261221) -> dict:
    """beta_c with exposure shuffled within major group (E, and so ER and ET, permuted together)."""
    w = df["weight"].to_numpy(float)
    fe1, fe2 = df["occ_id"].to_numpy(), df["gq_id"].to_numpy()
    y = g.partial_out(df["ytil"].to_numpy(float), fe1, fe2, w)
    post = (df["t"] >= g.qnum(g.BREAK)).to_numpy(float)
    R = df["R"].to_numpy(float)
    yrs = np.maximum(df["t"] - g.qnum(g.BREAK), 0).to_numpy(float) / 4.0

    def beta(E):
        cols = {"E": E * post, "ER": E * R, "ET": E * yrs}
        X = np.column_stack([g.partial_out(cols[t], fe1, fe2, w) for t in terms])
        sw = np.sqrt(w)
        b, *_ = np.linalg.lstsq(X * sw[:, None], y * sw, rcond=None)
        return float(b[list(terms).index("ER")])

    real = beta(df["E"].to_numpy(float))
    occ = df.groupby("code").agg(E=("E", "first"), grp=("major_group", "first"))
    rng = np.random.default_rng(seed)
    sims = np.empty(reps)
    for r in range(reps):
        perm = occ.groupby("grp")["E"].transform(lambda s: rng.permutation(s.to_numpy()))
        sims[r] = beta(df["code"].map(perm).to_numpy(float))
    return {"real_beta": real, "reps": reps,
            "shuffled_quantiles_2_5_50_97_5": [float(q) for q in np.quantile(sims, [0.025, 0.5, 0.975])],
            "p_one_sided": float(np.mean(sims <= real)), "p_two_sided": float(np.mean(np.abs(sims) >= abs(real)))}


# ---------------------------------------------------------------- placebos

ADS_BREAKS = ("2012Q4", "2013Q4", "2014Q4", "2015Q4", "2016Q4")   # as analysis/backtest.py
EMP_BREAKS = ("2017Q4", "2018Q2", "2018Q4", "2019Q2")


def placebo(pu, xu, draws: int) -> dict:
    """The real capability path from 2022 Q4, placed at fake breaks before AI.

    Job ads: backtest.py's design (16-quarter trend window ending two years
    before the fake break, three years after it). Employment: the H6 design
    (trend 2014 Q1 to 2016 Q4, data to 2019 Q4)."""
    import backtest as bt  # noqa: E402
    ads = bt.ads_panel_long()
    out = {"job_ads": [], "employment": []}
    for b in ADS_BREAKS:
        bq = pd.Period(b, freq="Q")
        window = (str(bq - 24), str(bq - 9))
        end = str(bq + 11)
        df = g.prepare(ads, xu, outcome="log_ads", window=window, end=end)
        shift = g.qnum(g.BREAK) - g.qnum(b)
        R = ramp_series(sorted(df["quarter"].unique()), break_q=b, shift=shift)
        df = add_terms(df, R, break_q=b)
        e = estimate(df, ("E", "ER"), draws, break_q=b)
        out["job_ads"].append({"fake_break": b, "data_to": end, "ER": e["ER"], "E": e["E"]})
    for b in EMP_BREAKS:
        df = g.prepare(pu, xu, outcome="log_emp", window=("2014Q1", "2016Q4"), end="2019Q4")
        shift = g.qnum(g.BREAK) - g.qnum(b)
        R = ramp_series(sorted(df["quarter"].unique()), break_q=b, shift=shift)
        df = add_terms(df, R, break_q=b)
        e = estimate(df, ("E", "ER"), draws, break_q=b)
        out["employment"].append({"fake_break": b, "data_to": "2019Q4", "ER": e["ER"], "E": e["E"]})
    for k in list(out):
        betas = [r["ER"]["beta"] for r in out[k]]
        out[k + "_spread"] = [min(betas), max(betas)] if betas else None
    return out


# ---------------------------------------------------------------- the run

def one_outcome(p, ex, outcome: str, draws: int, reps: int, end: str = END) -> dict:
    df0 = g.prepare(p, ex, outcome=outcome, end=end)
    qs = sorted(df0["quarter"].unique())
    df = add_terms(df0, ramp_series(qs))
    res = {"main": estimate(df, ("E", "ER"), draws)}
    res["main"]["ER"]["shuffle"] = shuffled(df, ("E", "ER"), reps)
    res["main"]["ER"]["mde_80"] = 2.8 * res["main"]["ER"]["se"]  # As section 13, item 3.
    res["S2_horse_race"] = estimate(df, ("E", "ER", "ET"), draws)
    res["ramp_only"] = estimate(df, ("ER",), draws)
    res["lags"] = {str(k): estimate(add_terms(df0, ramp_series(qs, lag=k)), ("E", "ER"), draws)["ER"] for k in LAGS}
    res["metr_v1_0_only"] = estimate(add_terms(df0, ramp_series(qs, suite="v1.0")), ("E", "ER"), draws)["ER"]
    res["ramp_by_quarter"] = {q: round(float(v), 4) for q, v in ramp_series([q for q in qs if q >= g.BREAK]).items()}
    res["n_post_quarters"] = int(sum(q >= g.BREAK for q in qs))
    return res


def eci_check(p, ex, draws: int) -> dict:
    """Section 14.7: the main model with the ECI ramp in place of METR's, per
    10 ECI points; employment and job ads to 2026 Q1, and job ads to 2026 Q4
    (ECI is measured to December 2026, so no frontier needs holding)."""
    out = {}
    for key, outcome, end in (("employment", "log_emp", END), ("job_ads", "log_ads", END), ("job_ads_to_2026Q4", "log_ads", None)):
        df0 = g.prepare(p, ex, outcome=outcome, end=end)
        qs = sorted(df0["quarter"].unique())
        df = add_terms(df0, eci_ramp(qs))
        e = estimate(df, ("E", "ER"), draws)
        hr = estimate(df, ("E", "ER", "ET"), draws)
        out[key] = {"per_10_points": e["ER"], "step": e["E"], "horse_race_per_10_points": hr["ER"],
                    "ramp_by_quarter": {q: round(float(v), 4) for q, v in eci_ramp([q for q in qs if q >= g.BREAK]).items()}}
    return out


def holm(ps: dict) -> dict:
    items = sorted(ps.items(), key=lambda kv: kv[1])
    m, out, run = len(items), {}, 0.0
    for i, (k, p) in enumerate(items):
        run = max(run, min(1.0, (m - i) * p))
        out[k] = run
    return out


def final_verdict(res: dict, spread=None) -> str:
    """Section 14.4. Supported (linked to capability) needs the main term to
    meet the section 5 rule, the horse-race capability term to exclude zero
    below zero, and, for job ads, the main term to lie outside the placebo
    spread. A main term that meets the rule without the rest is reported as
    a widening gap not attributable to capability."""
    m = res["main"]["ER"]
    v = m["verdict"]
    if v != "Supported":
        return v
    hr = res["S2_horse_race"]["ER"]
    if spread is not None and spread[0] <= m["beta"] <= spread[1]:
        return "Inconclusive (inside the placebo spread)"
    if not hr["ci95"][1] < 0:
        return "Widening, not attributable to capability"
    return "Supported"


def run(draws: int = 999, reps: int = 500) -> dict:
    import hypotheses as hy  # noqa: E402
    pu, xu = hy.panel("unit"), hy.exposure("unit")
    T = {"H8a_job_ads": one_outcome(pu, xu, "log_ads", draws, reps),
         "H8b_employment": one_outcome(pu, xu, "log_emp", draws, reps)}
    # Job ads to 2026 Q4, frontier held at its 2026 Q1 value (a lower bound on capability).
    df0 = g.prepare(pu, xu, outcome="log_ads")
    qs = sorted(df0["quarter"].unique())
    T["H8a_job_ads"]["to_2026Q4_frontier_held"] = estimate(add_terms(df0, ramp_series(qs, hold_after=END)), ("E", "ER"), draws)["ER"]
    T["placebo"] = placebo(pu, xu, draws)

    ads = T["H8a_job_ads"]["main"]["ER"]
    verdicts = {"H8a": final_verdict(T["H8a_job_ads"], T["placebo"]["job_ads_spread"]),
                "H8b": final_verdict(T["H8b_employment"])}
    return {"spec": SPEC, "run_date": dt.date.today().isoformat(), "draws": draws, "seed": 20261220,
            "sesoi_per_doubling": SESOI, "end": END, "verdicts": verdicts,
            "holm": holm({"H8a": ads["p_boot"], "H8b": T["H8b_employment"]["main"]["ER"]["p_boot"]}),
            "tests": T}


# ---------------------------------------------------------------- power

def simulate(exposure: pd.DataFrame, per_doubling: float, sigma: float, seed: int, rho=0.5, step=0.0,
             end: str = END) -> pd.DataFrame:
    """gradient.simulate_panel with no step effect, plus per_doubling x E x R_t
    (and an optional one-off step), on the real capability path."""
    p = g.simulate_panel(exposure, effect=step, sigma=sigma, rho=rho, seed=seed, end=end)
    E = g.standardise(exposure["automation"])
    E.index = exposure["code"].to_numpy()
    R = ramp_series(sorted(p["quarter"].unique()))
    p["y"] = p["y"] + per_doubling * p["code"].map(E).to_numpy(float) * p["quarter"].map(R).to_numpy(float)
    return p


def power(exposure, per_doubling, sigma, reps=40, draws=199) -> dict:
    counts = {"Supported": 0, "Rejected": 0, "Inconclusive": 0}
    betas = []
    for r in range(reps):
        p = simulate(exposure, per_doubling, sigma, seed=r)
        df0 = g.prepare(p, exposure)
        df = add_terms(df0, ramp_series(sorted(df0["quarter"].unique())))
        e = estimate(df, ("E", "ER"), draws)["ER"]
        counts[e["verdict"]] += 1
        betas.append(e["beta"])
    return {k: v / reps for k, v in counts.items()} | {"mean_beta": float(np.mean(betas))}


def pc(x):
    return f"{100 * x:+.2f}%".replace("-", "\u2212")


def summary(R: dict) -> dict:
    s = {}
    for k in ("H8a_job_ads", "H8b_employment"):
        m = R["tests"][k]["main"]["ER"]
        hr = R["tests"][k]["S2_horse_race"]["ER"]
        s[k] = (f"{pc(m['beta'])} per SD of exposure per doubling of the frontier horizon "
                f"(95% {pc(m['ci95'][0])} to {pc(m['ci95'][1])}; shuffle p {m['shuffle']['p_one_sided']:.2f}); "
                f"step term {pc(R['tests'][k]['main']['E']['beta'])}; with a time ramp beside it {pc(hr['beta'])} "
                f"({pc(hr['ci95'][0])} to {pc(hr['ci95'][1])}).")
    return s


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    r = sub.add_parser("run")
    r.add_argument("--out", default=os.path.join(cap.ROOT, "analysis", "results", "h8-v1.json"))
    r.add_argument("--draws", type=int, default=999)
    r.add_argument("--reps", type=int, default=500)
    c = sub.add_parser("eci", help="Add the ECI check (section 14.7) to an existing results file")
    c.add_argument("--out", default=os.path.join(cap.ROOT, "analysis", "results", "h8-v1.json"))
    c.add_argument("--draws", type=int, default=999)
    p = sub.add_parser("power")
    p.add_argument("--sigma", type=float, nargs="+", default=[0.05, 0.11])
    p.add_argument("--per-doubling", type=float, nargs="+", default=[-0.0025, -0.005, -0.01, 0.0])
    p.add_argument("--reps", type=int, default=40)
    p.add_argument("--draws", type=int, default=199)
    a = ap.parse_args(argv)
    if a.cmd == "power":
        ex = g.load_exposure(os.path.join(cap.ROOT, "data", "occupations.json"))
        out = {f"sigma {s}, effect {e}": power(ex, e, s, a.reps, a.draws) for s in a.sigma for e in a.per_doubling}
        print(json.dumps(out, indent=1))
        return 0
    if a.cmd == "eci":
        import hypotheses as hy  # noqa: E402
        with open(a.out, encoding="utf-8") as fh:
            R = json.load(fh)
        R["tests"]["eci_check"] = eci_check(hy.panel("unit"), hy.exposure("unit"), a.draws)
        R["eci_source"] = cap.ECI_SOURCE
        with open(a.out, "w", encoding="utf-8") as fh:
            json.dump(R, fh, indent=1, default=float)
            fh.write("\n")
        print(json.dumps({k: {"beta": v["per_10_points"]["beta"], "ci95": v["per_10_points"]["ci95"],
                              "horse": v["horse_race_per_10_points"]["ci95"]} for k, v in R["tests"]["eci_check"].items()}, indent=1))
        return 0
    R = run(a.draws, a.reps)
    R["summary"] = summary(R)
    os.makedirs(os.path.dirname(a.out), exist_ok=True)
    with open(a.out, "w", encoding="utf-8") as fh:
        json.dump(R, fh, indent=1, default=float)
        fh.write("\n")
    print(json.dumps({"verdicts": R["verdicts"], "holm": R["holm"], "summary": R["summary"]}, indent=1, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
