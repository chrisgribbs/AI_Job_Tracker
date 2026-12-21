"""Checks that the H8 capability model (analysis/h8.py) recovers a known
per-doubling effect, finds none when there is none, and tells a capability
ramp from a steady time trend.

Run from the repository root: python -I analysis/test_h8.py
"""
import os
import sys

import numpy as np

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import capability as cap  # noqa: E402
import gradient as g  # noqa: E402
import h8  # noqa: E402

EX = g.load_exposure(os.path.join(cap.ROOT, "data", "occupations.json"))
fails = 0


def ok(cond, msg):
    global fails
    print(("PASS " if cond else "FAIL ") + msg)
    fails += 0 if cond else 1


# The METR fit reproduces a known logistic curve.
rng = np.random.default_rng(0)
x = rng.uniform(-3, 10, 20000)
y = (rng.uniform(size=x.size) < 1 / (1 + np.exp(-(3.0 - 0.6 * x)))).astype(float)
a, b = cap.logistic_fit(x, y, np.full(x.size, 1 / x.size))
ok(abs(-a / b - 5.0) < 0.15, f"logistic fit recovers a 2^5-minute horizon (got 2^{-a / b:.2f})")

# The frontier never falls and is zero-based at the break.
qs = [str(p) for p in g.pd.period_range("2021Q1", "2026Q1", freq="Q")]
R = h8.ramp_series(qs)
ok((R.diff().dropna() >= -1e-12).all(), "the ramp never falls")
ok(R[[q for q in qs if q < "2022Q4"]].eq(0).all() and R["2022Q4"] == 0, "the ramp is zero up to and at the break")
ok(R["2026Q1"] > 6, f"frontier rose by more than six doublings from 2022 Q4 to 2026 Q1 (got {R['2026Q1']:.2f})")
lag2 = h8.ramp_series(qs, lag=2)
ok(abs(lag2["2026Q1"] - R["2025Q3"]) < 1e-9, "a two-quarter lag uses the frontier two quarters earlier")

# Planted per-doubling effect is recovered and Supported.
p = h8.simulate(EX, -0.005, 0.02, seed=1)
df = h8.add_terms(g.prepare(p, EX), h8.ramp_series(sorted(p["quarter"].unique())))
e = h8.estimate(df, ("E", "ER"), 199)["ER"]
ok(e["ci95"][0] < -0.005 < e["ci95"][1] and e["verdict"] == "Supported",
   f"planted -0.5%/doubling recovered and Supported (got {e['beta']:.4f})")

# No effect: not Supported.
p0 = h8.simulate(EX, 0.0, 0.02, seed=2)
df0 = h8.add_terms(g.prepare(p0, EX), h8.ramp_series(sorted(p0["quarter"].unique())))
e0 = h8.estimate(df0, ("E", "ER"), 199)["ER"]
ok(e0["verdict"] != "Supported", f"no effect is not Supported (got {e0['beta']:.4f})")

# A one-off step only: the step term takes it, the ramp does not.
ps = h8.simulate(EX, 0.0, 0.02, seed=3, step=-0.03)
dfs = h8.add_terms(g.prepare(ps, EX), h8.ramp_series(sorted(ps["quarter"].unique())))
es = h8.estimate(dfs, ("E", "ER"), 199)
ok(es["E"]["beta"] < -0.02 and es["ER"]["verdict"] != "Supported", "a one-off step loads on the step term, not the capability ramp")

# A steady time trend after the break: in the horse race the time ramp takes it.
pt = g.simulate_panel(EX, effect=0.0, sigma=0.02, seed=4, end=h8.END)
Es = g.standardise(EX["automation"])
Es.index = EX["code"].to_numpy()
yrs = np.maximum(g.quarter_index(pt["quarter"]) - g.qnum(g.BREAK), 0) / 4
pt["y"] = pt["y"] - 0.01 * pt["code"].map(Es).to_numpy(float) * yrs.to_numpy(float)
dft = h8.add_terms(g.prepare(pt, EX), h8.ramp_series(sorted(pt["quarter"].unique())))
et = h8.estimate(dft, ("E", "ER", "ET"), 199)
ok(et["ET"]["beta"] < -0.005 and et["ER"]["ci95"][0] < 0 < et["ER"]["ci95"][1],
   f"a steady time trend loads on the time ramp in the horse race (time {et['ET']['beta']:.4f}, capability {et['ER']['beta']:.4f})")

print(f"\n{fails} failed")
sys.exit(1 if fails else 0)
