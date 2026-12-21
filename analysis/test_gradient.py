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

# History files (data/history/*.csv): mid-quarter months become quarters, noise uses the pre-period only.
import tempfile, numpy as np  # noqa: E402
rows = ["code,period,value"]
for i, per in enumerate(g.pd.period_range("2014-02", "2026-02", freq="3M")):
    v = 1000 * (1.01 ** i) * (1.5 if per.year >= 2023 else 1.0)  # A jump after 2022 must not affect sigma.
    rows.append(f"1111,{per.strftime('%Y-%m')},{v:.0f}")
with tempfile.NamedTemporaryFile("w", suffix=".csv", delete=False) as fh:
    fh.write("\n".join(rows))
h = g.load_history(fh.name)
ok(h["quarter"].iloc[0] == "2014Q1" and h["quarter"].iloc[-1] == "2026Q1", "history periods map to quarters")
ok(g.noise_sd(h)["median"] < 0.01, "noise SD is measured on the pre-period only")
os.unlink(fh.name)


# Additions from the JSA comparison (Dec 2026).
# Two-sided verdict (H5): an effect in either direction can be Supported.
up = g.Estimate("E x post", 0.02, 0.005, 0.0, (0.01, 0.03), (0.012, 0.028), 100, 10)
ok(g.verdict(up, 0.01, direction=0) == "Supported" and g.verdict(up, 0.01) != "Supported",
   "two-sided verdict supports a rise; the one-sided (fall) verdict does not")

# JSA groups: losers 1, gainers 0, everything else dropped; entry share parsed from notes.
ok(set(EX["jsa"].dropna().unique()) == {0.0, 1.0} and EX.loc[EX["code"] == "5311", "jsa"].iloc[0] == 1.0
   and EX.loc[EX["code"] == "8111", "jsa"].iloc[0] == 0.0, "JSA scenario losers and gainers are flagged by minor group")
ok(EX["entry"].dropna().between(0, 1).all() and EX["entry"].notna().sum() > 200, "entry-level share of ads is read from the notes")

# S1: a planted 3% gap between JSA losers and gainers is recovered with quarter fixed effects.
sim = g.simulate_panel(EX, effect=0.0, sigma=0.01, seed=5)
gap = sim["code"].map(EX.set_index("code")["jsa"]).fillna(0).to_numpy()
post = (g.quarter_index(sim["quarter"]) >= g.qnum(g.BREAK)).to_numpy(float)
sim["y"] = sim["y"] - 0.03 * gap * post
dfj = g.prepare(sim, EX, dose="jsa", group_fe=False)
ej = g.pooled(dfj, draws=199)[0]
ok(dfj["code"].nunique() == 41 and ej.ci95[0] < -0.03 < ej.ci95[1] and ej.ci95[1] < 0,
   f"S1 recovers a planted 3% gap between JSA losers and gainers (got {ej.beta:.4f})")

# H2b: an effect that grows with the entry-level share is picked up by the E x M term.
sim2 = g.simulate_panel(EX, effect=0.0, sigma=0.01, seed=6)
ent = EX.set_index("code")["entry"]
Ez = g.standardise(EX.set_index("code")["automation"])
Mz = g.standardise(ent.dropna())
em = sim2["code"].map(Ez * Mz).fillna(0).to_numpy()
post2 = (g.quarter_index(sim2["quarter"]) >= g.qnum(g.BREAK)).to_numpy(float)
sim2["y"] = sim2["y"] - 0.02 * em * post2
dfm = g.prepare(sim2, EX, moderator="entry")
e_e, e_m, e_em = g.pooled(dfm, terms=("E", "M", "EM"), draws=199)
ok(e_em.ci95[1] < 0 and abs(e_e.beta) < 0.01, f"H2b moderator term recovers a planted interaction (got {e_em.beta:.4f})")

# Sub-major groups: unit-group levels are summed by the first two digits, then logged.
rows = ["code,period,value"]
for per in g.pd.period_range("2014-02", "2015-02", freq="3M"):
    rows += [f"1111,{per.strftime('%Y-%m')},100", f"1112,{per.strftime('%Y-%m')},300", f"1211,{per.strftime('%Y-%m')},50"]
with tempfile.NamedTemporaryFile("w", suffix=".csv", delete=False) as fh:
    fh.write("\n".join(rows))
hs = g.load_history(fh.name, level="submajor")
ok(sorted(hs["code"].unique()) == ["11", "12"] and abs(hs.loc[hs["code"] == "11", "y"].iloc[0] - np.log(400)) < 1e-9,
   "sub-major aggregation sums unit groups before taking logs")
w = g.pre_weights(fh.name)
sm = g.to_submajor(EX[EX["code"].isin(["1111", "1112"])], w)
x1, x2 = EX.set_index("code").loc[["1111", "1112"], "automation"]
ok(abs(sm["automation"].iloc[0] - (100 * x1 + 300 * x2) / 400) < 1e-9, "sub-major exposure is weighted by pre-2020 employment")
os.unlink(fh.name)

# Checks added after the literature review (analysis/robustness.py, method 2.4).
import robustness as rb  # noqa: E402

# Exposure bands: five bands of roughly equal employment, and a planted -3% per SD
# effect shows up as a gap that grows from the least to the most exposed band.
pb = g.simulate_panel(EX, effect=-0.03, sigma=0.01, seed=7)
dfb = g.prepare(pb, EX)
bn = rb.add_bands(dfb)
shares = dfb.groupby("band")["weight"].sum() / dfb["weight"].sum()
ok(bn == ["B2", "B3", "B4", "B5"] and shares.between(0.1, 0.3).all(), "exposure bands split employment into fifths")
eb = g.pooled(dfb, terms=tuple(bn), draws=99)
ok(eb[-1].beta < eb[0].beta < 0 and eb[-1].ci95[1] < 0, f"a planted effect grows across exposure bands (top band {eb[-1].beta:.4f})")

# Relative magnitudes: M = 0 gives the usual interval; larger M widens it; a clear
# planted effect has a positive breakdown value, and no effect has none.
names, beta, V = rb.event_study_cov(g.prepare(pb, EX))
rm = rb.relative_magnitudes(names, beta, V)
widths = [r["hi95"] - r["lo95"] for r in rm["intervals"]]
ok(abs(rm["intervals"][0]["lo95"] - rm["ci95"][0]) < 1e-12 and all(b > a for a, b in zip(widths, widths[1:])),
   "sensitivity intervals start at the usual interval and widen with M")
ok(rm["post_average"] < -0.02 and (rm["breakdown_M"] or 0) > 0, f"a clear planted effect survives some trend drift (breakdown M {rm['breakdown_M']})")
n0, b0, V0 = rb.event_study_cov(g.prepare(panel0, EX))
ok(not rb.relative_magnitudes(n0, b0, V0)["breakdown_M"], "with no effect the usual interval includes zero (no breakdown value)")

# Holm step-down (H1 to H5 family): textbook example, adjusted p-values are
# monotone and capped at 1.
import hypotheses as hy_holm  # noqa: E402
hp = hy_holm.holm({"a": 0.01, "b": 0.04, "c": 0.03, "d": 0.005})
ok(all(abs(hp[k] - v) < 1e-12 for k, v in {"d": 0.02, "a": 0.03, "c": 0.06, "b": 0.06}.items()),
   "Holm adjusted p-values match the textbook step-down")
ok(hy_holm.holm({"a": 0.6, "b": 0.9})["b"] == 1.0, "Holm caps adjusted p-values at 1")

# Amendment 3: minimum detectable effect and whether H6 can ever come out Rejected.
import amendment3 as a3  # noqa: E402
m = a3.mde_table({"H6": {"fake_break": {"se": 0.017, "ci95": [-0.008, 0.062], "ci90": [-0.0008, 0.0548], "sesoi": 0.01}},
                  "H1": {"main": {"se": 0.0232, "ci95": [-0.084, 0.010], "sesoi": 0.01}}})
ok(abs(m["H1.main"]["mde80"] - 2.8 * 0.0232) < 1e-5, "minimum detectable effect is 2.8 standard errors")
ok(m["H6.fake_break"]["can_be_rejected"] is False, "a 90% interval wider than +/- SESOI cannot give Rejected")

# OSCA mapping: equal-share flows, typing and flow-weighted exposure.
import osca  # noqa: E402
import pandas as pd  # noqa: E402
corr = pd.DataFrame({"anzsco": ["111111", "111112", "222111", "222111", "333111"],
                     "osca":   ["911131", "911131", "922131", "933131", "933132"]})
emp = pd.Series({"1111": 100.0, "2221": 200.0, "3331": 50.0})
fl = osca.provisional_flow(corr, emp)
ok(abs(fl["flow"].sum() - 350.0) < 1e-9 and abs(fl.set_index(["anzsco_ug", "osca_ug"]).loc[("2221", "9331"), "flow"] - 100.0) < 1e-9,
   "OSCA flow keeps every person and splits a two-way occupation equally")
exd = pd.DataFrame({"code": ["1111", "2221", "3331"], "automation": [0.2, 0.6, 0.3], "augmentation": [0.1, 0.5, 0.2]})
sc = osca.score(fl, exd).set_index("osca_ug")
ok(sc.loc["9111", "type"] == "one_to_one" and sc.loc["9221", "type"] == "split" and sc.loc["9331", "type"] == "merged",
   "OSCA unit groups are typed one-to-one, split or merged")
ok(abs(sc.loc["9331", "automation"] - (100 * 0.6 + 50 * 0.3) / 150) < 1e-9 and sc.loc["9331", "automation_max"] == 0.6,
   "a merged unit group's exposure is the employment-weighted mean of its sources, with their range kept")

print(f"{fails} failed" if fails else "All passed")
sys.exit(1 if fails else 0)
