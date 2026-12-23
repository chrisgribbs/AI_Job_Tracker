"""Back-test of the fixed method: how it would have read in hindsight.

This is a check on the method, not part of the fixed test plan
(docs/PREREGISTRATION.md). Nothing here changes a verdict. It asks three
questions, using only the files in data/history/:

1. Replay since ChatGPT (30 November 2022). If the method had been run at
   each half-year since then, using only the quarters published up to that
   point, what would it have said, and how much did the answer move?
   Generative AI only reached the labour market at scale from late 2022, so
   2022 Q4 stays the break throughout; there is nothing to replay before it.

2. Placebo back-test. Before ChatGPT (released 30 November 2022) there was no generative AI to find. So
   if the method is pointed at fake "AI arrival" dates in years with no AI,
   it should find nothing about 95% of the time. Job ads go back to 2006,
   so they give several fake dates (2012 to 2016); employment by unit group
   starts in 2014 and gives a few (2017 to 2019).

3. Shuffled exposure. Keep the real post-2022 data but give each
   occupation the exposure score of another occupation in the same major
   group, at random, many times. That shows how large an "effect" the
   method finds with scores that mean nothing, against the real one.

Every run uses the same detrending, fixed effects, weights and wild
cluster bootstrap as analysis/hypotheses.py. Limits: the data are today's
revised releases, not what was published at each date, and the JSA
exposure scores themselves were published in 2025, so the replay shows
what the method would have said with today's scores, not what anyone
could have run in 2023.

    python -I analysis/backtest.py --out analysis/results/backtest-v1.json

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

ROOT = hy.ROOT
UR_LONG = os.path.join(ROOT, "data", "history", "abs_unemployment_rate_2004.csv")

# Replay dates: the last quarter the method would have seen.
REPLAY_EMP = ["2023Q2", "2023Q4", "2024Q2", "2024Q4", "2025Q2", "2025Q4", "2026Q1"]
REPLAY_ADS = REPLAY_EMP + ["2026Q2", "2026Q3", "2026Q4"]

# Placebo designs. Job ads: four-year trend window, two quiet years, then a
# three-year "post" period, all before COVID. Employment: the H6 design
# (trend 2014 Q1 to 2016 Q4) with the fake break moved across 2017 to 2019.
ADS_BREAKS = ["2012Q4", "2013Q4", "2014Q4", "2015Q4", "2016Q4"]
EMP_BREAKS = ["2017Q4", "2018Q2", "2018Q4", "2019Q2"]


def cycle_long() -> pd.DataFrame:
    """Quarterly mean of the seasonally adjusted unemployment rate from 2004
    (same ABS series as data/history/abs_unemployment_rate.csv, longer)."""
    u = pd.read_csv(UR_LONG)
    u["quarter"] = pd.PeriodIndex(u["period"], freq="M").asfreq("Q").astype(str)
    return u.groupby("quarter", as_index=False)["value"].mean().rename(columns={"value": "cycle"})


def ads_panel_long() -> pd.DataFrame:
    """Unit-group job ads from 2006 with 2021 employment weights and the long cycle term."""
    p = hy.log_of(hy.lv("ads"), "log_ads")
    p["weight"] = p["code"].map(hy.weights_2021("unit"))
    p = p[p["weight"] > 0]
    return p.merge(cycle_long(), on="quarter", how="left")


def one(df: pd.DataFrame, sesoi: float, break_q: str, draws: int, direction: int = -1) -> dict:
    e = g.pooled(df, break_q=break_q, draws=draws)[0]
    lo, hi = e.ci95
    return asdict(e) | {"verdict": g.verdict(e, sesoi, direction), "excludes_zero": bool(hi < 0 or lo > 0)}


def replay(pu, xu, draws: int) -> dict:
    out = {"H1_employment": [], "H4_job_ads": [], "H5_hours_per_worker": [], "S1_jsa_losers_minus_gainers": []}
    for end in REPLAY_EMP:
        for key, outcome, sesoi, kw, d in (
            ("H1_employment", "log_emp", 0.01, {}, -1),
            ("H5_hours_per_worker", "log_hours_pc", 0.005, {}, 0),
            ("S1_jsa_losers_minus_gainers", "log_emp", 0.02, {"dose": "jsa", "group_fe": False}, -1),
        ):
            df = g.prepare(pu, xu, outcome=outcome, end=end, **kw)
            out[key].append({"data_to": end, **one(df, sesoi, g.BREAK, draws, d)})
    for end in REPLAY_ADS:
        df = g.prepare(pu, xu, outcome="log_ads", end=end)
        out["H4_job_ads"].append({"data_to": end, **one(df, 0.01, g.BREAK, draws)})
    return out


def placebo(pu, xu, draws: int) -> dict:
    ads = ads_panel_long()
    rows_ads, rows_emp = [], []
    for b in ADS_BREAKS:
        bq = pd.Period(b, freq="Q")
        window = (str(bq - 24), str(bq - 9))  # 16 quarters, ending two years before the break
        end = str(bq + 11)                    # three years of "post"
        df = g.prepare(ads, xu, outcome="log_ads", window=window, end=end)
        rows_ads.append({"fake_break": b, "trend_window": list(window), "data_to": end, **one(df, 0.01, b, draws)})
    for b in EMP_BREAKS:
        df = g.prepare(pu, xu, outcome="log_emp", window=("2014Q1", "2016Q4"), end="2019Q4")
        rows_emp.append({"fake_break": b, "trend_window": ["2014Q1", "2016Q4"], "data_to": "2019Q4",
                         **one(df, 0.01, b, draws)})
    return {"job_ads": rows_ads, "employment": rows_emp}


def shuffled(pu, xu, outcome: str, reps: int, seed=20261221) -> dict:
    """Point estimates with exposure shuffled within major group, against the real one."""
    df = g.prepare(pu, xu, outcome=outcome)
    post = (df["t"] >= g.qnum(g.BREAK)).to_numpy(float)
    w = df["weight"].to_numpy(float)
    fe1, fe2 = df["occ_id"].to_numpy(), df["gq_id"].to_numpy()
    y = g.partial_out(df["ytil"].to_numpy(float), fe1, fe2, w)

    def beta(E: np.ndarray) -> float:
        x = g.partial_out(E * post, fe1, fe2, w)
        return float((w * x * y).sum() / (w * x * x).sum())

    real = beta(df["E"].to_numpy(float))
    occ = df.groupby("code").agg(E=("E", "first"), grp=("major_group", "first"))
    rng = np.random.default_rng(seed)
    sims = np.empty(reps)
    for r in range(reps):
        perm = occ.groupby("grp")["E"].transform(lambda s: rng.permutation(s.to_numpy()))
        sims[r] = beta(df["code"].map(perm).to_numpy(float))
    return {"outcome": outcome, "real_beta": real, "reps": reps,
            "shuffled_beta_quantiles_2_5_50_97_5": [float(q) for q in np.quantile(sims, [0.025, 0.5, 0.975])],
            "share_shuffled_at_or_below_real": float(np.mean(sims <= real)),
            "share_shuffled_as_extreme": float(np.mean(np.abs(sims) >= abs(real)))}


def run(draws=999, reps=500) -> dict:
    pu, xu = hy.panel("unit"), hy.exposure("unit")
    R = {"run_date": dt.date.today().isoformat(), "draws": draws, "seed": 20261220,
         "note": "Hindsight check of the fixed method; not part of the fixed test plan and never used to change a verdict.",
         "replay": replay(pu, xu, draws), "placebo": placebo(pu, xu, draws),
         "shuffled_exposure": [shuffled(pu, xu, "log_emp", reps), shuffled(pu, xu, "log_ads", reps)]}
    pl = R["placebo"]["job_ads"] + R["placebo"]["employment"]
    R["summary"] = {
        "placebo_runs": len(pl),
        "placebo_false_alarms_supported": sum(r["verdict"] == "Supported" for r in pl),
        "placebo_interval_excludes_zero": sum(r["excludes_zero"] for r in pl),
        "placebo_expected_by_chance_excluding_zero": round(0.05 * len(pl), 2),
    }
    return R


def pc(x):
    return f"{100 * x:+.1f}%".replace("-", "\u2212")


def table(R: dict) -> str:
    lines = []
    for k, rows in R["replay"].items():
        lines.append(f"\n{k}")
        for r in rows:
            lines.append(f"  to {r['data_to']}: {pc(r['beta'])} [{pc(r['ci95'][0])}, {pc(r['ci95'][1])}] {r['verdict']}")
    for k, rows in R["placebo"].items():
        lines.append(f"\nplacebo {k}")
        for r in rows:
            lines.append(f"  fake {r['fake_break']}: {pc(r['beta'])} [{pc(r['ci95'][0])}, {pc(r['ci95'][1])}] "
                         f"{r['verdict']}{' (excludes 0)' if r['excludes_zero'] else ''}")
    for s in R["shuffled_exposure"]:
        q = s["shuffled_beta_quantiles_2_5_50_97_5"]
        lines.append(f"\nshuffled {s['outcome']}: real {pc(s['real_beta'])}; shuffled 95% {pc(q[0])} to {pc(q[2])}; "
                     f"share as extreme {s['share_shuffled_as_extreme']:.3f}")
    lines.append("\n" + json.dumps(R["summary"]))
    return "\n".join(lines)


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--out", default=os.path.join(ROOT, "analysis", "results", "backtest-v1.json"))
    ap.add_argument("--draws", type=int, default=999)
    ap.add_argument("--reps", type=int, default=500)
    a = ap.parse_args(argv)
    R = run(a.draws, a.reps)
    os.makedirs(os.path.dirname(a.out), exist_ok=True)
    with open(a.out, "w", encoding="utf-8") as fh:
        json.dump(R, fh, indent=1, default=float)
        fh.write("\n")
    print(table(R))
    return 0


if __name__ == "__main__":
    sys.exit(main())
