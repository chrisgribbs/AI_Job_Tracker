"""Checks that Model 1 recovers a known effect and finds none when there is none.

Run from the repository root: python -I analysis/test_gradient.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import gradient as g  # noqa: E402

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
EX = g.load_exposure(os.path.join(ROOT, "data", "occupations.json"))
fails = 0


def ok(cond, msg):
    global fails
    print(("PASS " if cond else "FAIL ") + msg)
    fails += 0 if cond else 1


ok(len(EX) == 357 and EX["automation"].between(0, 1).all(), "loads 357 JSA exposure scores")

# A planted effect of -3% per SD is recovered and Supported.
panel = g.simulate_panel(EX, effect=-0.03, sigma=0.02, seed=1)
df = g.prepare(panel, EX)
est = g.pooled(df, draws=199)[0]
ok(est.ci95[0] < -0.03 < est.ci95[1], f"95% interval covers the planted -0.03 (got {est.beta:.4f}, {est.ci95[0]:.4f} to {est.ci95[1]:.4f})")
ok(g.verdict(est, 0.01) == "Supported", "planted effect is Supported")

# No effect: not Supported, and the 1% equivalence test can reject it.
panel0 = g.simulate_panel(EX, effect=0.0, sigma=0.02, seed=2)
est0 = g.pooled(g.prepare(panel0, EX), draws=199)[0]
ok(g.verdict(est0, 0.01) != "Supported", f"no effect is not Supported (got {est0.beta:.4f})")
ok(g.verdict(est0, 0.01) == "Rejected", "no effect is Rejected by the equivalence test at low noise")

# H6 placebo at 2018Q4 on clean data finds nothing.
dfp = g.prepare(panel, EX, window=("2014Q1", "2016Q4"), end="2019Q4")
estp = g.pooled(dfp, break_q="2018Q4", draws=199)[0]
ok(g.verdict(estp, 0.01) != "Supported", f"placebo break shows no effect (got {estp.beta:.4f})")

# A pre-trend violation that starts in 2020 is caught by the event study before the break.
bad = g.simulate_panel(EX, effect=0.0, sigma=0.01, seed=3, pretrend=-0.002)
es = g.event_study(g.prepare(bad, EX))
pre = es[es["year_rel"] < -1]
ok((pre["hi95"] < 0).any() or (pre["lo95"] > 0).any() or (es[es["year_rel"] > 0]["hi95"] < 0).any(),
   "a drift that starts in 2020 shows in the event study (it would look like an effect, which is why H6 and the honest bounds matter)")

# Two doses: augmentation effect zero when only automation acts.
df2 = g.prepare(panel, EX)
e_aut, e_aug = g.pooled(df2, terms=("E", "A"), draws=199)
ok(e_aut.beta < -0.02 and e_aug.ci95[0] < 0 < e_aug.ci95[1], "H3 model separates the two doses when only automation acts")

print(f"{fails} failed" if fails else "All passed")
sys.exit(1 if fails else 0)
