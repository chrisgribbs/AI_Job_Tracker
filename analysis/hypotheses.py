"""Run the fixed tests of H1 to H6 and the secondary checks H2b and S1.

The specification is the one in docs/PREREGISTRATION.md and data/hypotheses.json
as fixed on 20 December 2026 (commit c6655ca). This script only assembles the
panels that the specification calls for (2021 employment weights and the
unemployment-rate cycle term, which the `fit --history` shortcut leaves out),
calls the functions in gradient.py exactly as the commands in section 4 do,
applies the verdict rules in section 5, and writes every estimate, interval,
verdict and event study to a JSON file. With --write it records the verdicts
and a plain-English summary in data/hypotheses.json.

    python -I analysis/hypotheses.py --out analysis/results/hypotheses-v1.json --write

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

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
H = os.path.join(ROOT, "data", "history")
FILES = {
    "emp": os.path.join(H, "abs_eq08_employment.csv"),
    "hours": os.path.join(H, "abs_eq08_hours.csv"),
    "ads": os.path.join(H, "jsa_ivi_ads.csv"),
    "emp_1524": os.path.join(H, "abs_eq07a_employment_1524.csv"),
    "emp_35plus": os.path.join(H, "abs_eq07a_employment_35plus.csv"),
    "ur": os.path.join(H, "abs_unemployment_rate.csv"),
}
SPEC = {"date": "2026-12-20", "commit": "c6655ca"}


def lv(key: str, level: str = "unit") -> pd.DataFrame:
    """Quarterly levels of one data/history file, summed to sub-major groups if asked
    (gradient.load_history keeps only unit groups present in every quarter)."""
    return g.load_history(FILES[key], "v", log=False, level=level)


def log_of(d: pd.DataFrame, name: str) -> pd.DataFrame:
    d = d[d["v"] > 0].copy()
    d[name] = np.log(d["v"])
    return d[["code", "quarter", name]]


def weights_2021(level: str) -> pd.Series:
    """2021 employment (mean of the four 2021 quarters), by unit group or summed by sub-major group."""
    e = lv("emp")
    w = e[e["quarter"].str.startswith("2021")].groupby("code")["v"].mean()
    return w.groupby(w.index.str[:2]).sum() if level == "submajor" else w


def cycle() -> pd.DataFrame:
    u = pd.read_csv(FILES["ur"])
    u["quarter"] = pd.PeriodIndex(u["period"], freq="M").asfreq("Q").astype(str)
    return u.groupby("quarter", as_index=False)["value"].mean().rename(columns={"value": "cycle"})


def panel(level: str) -> pd.DataFrame:
    """Every outcome at one level, with weights and the cycle term."""
    emp, hrs = lv("emp", level), lv("hours", level)
    p = log_of(emp, "log_emp")
    hp = hrs.merge(emp, on=["code", "quarter"], suffixes=("_h", "_e"))
    hp["v"] = hp["v_h"] / hp["v_e"]
    p = p.merge(log_of(hp, "log_hours_pc"), on=["code", "quarter"], how="outer")
    if level == "unit":
        p = p.merge(log_of(lv("ads"), "log_ads"), on=["code", "quarter"], how="outer")
    else:  # EQ07a is published by sub-major group already.
        p = p.merge(log_of(lv("emp_1524"), "log_emp_1524"), on=["code", "quarter"], how="outer")
        p = p.merge(log_of(lv("emp_35plus"), "log_emp_35plus"), on=["code", "quarter"], how="outer")
    p["weight"] = p["code"].map(weights_2021(level))
    p = p[p["weight"] > 0]
    return p.merge(cycle(), on="quarter", how="left")


def exposure(level: str) -> pd.DataFrame:
    ex = g.load_exposure(os.path.join(ROOT, "data", "occupations.json"))
    return g.to_submajor(ex, g.pre_weights(FILES["emp"])) if level == "submajor" else ex


def fit(p, ex, outcome, sesoi, direction=-1, terms=("E",), minus=None, dose="automation",
        placebo=False, group_fe=True, moderator=None, draws=999, events=True, aug_two_sided=True):
    """One run of Model 1, as `gradient.py fit` does it, returning each term with its verdict."""
    if placebo:
        df = g.prepare(p, ex, dose, outcome, minus, window=("2014Q1", "2016Q4"), end="2019Q4",
                       group_fe=group_fe, moderator=moderator)
        ests = g.pooled(df, break_q="2018Q4", terms=terms, draws=draws)
    else:
        df = g.prepare(p, ex, dose, outcome, minus, group_fe=group_fe, moderator=moderator)
        ests = g.pooled(df, terms=terms, draws=draws)
    out = {}
    for e in ests:
        d = 0 if (aug_two_sided and e.term == "A x post") else direction
        out[e.term.split(" ")[0]] = asdict(e) | {"verdict": g.verdict(e, sesoi, d), "sesoi": sesoi,
                                                 "direction": {-1: "fall", 1: "rise", 0: "either"}[d]}
    es = g.event_study(df).round(5).to_dict(orient="records") if events and not placebo else None
    return out, es


def holm(ps: dict) -> dict:
    items = sorted(ps.items(), key=lambda kv: kv[1])
    m, out, run = len(items), {}, 0.0
    for i, (k, p) in enumerate(items):
        run = max(run, min(1.0, (m - i) * p))
        out[k] = run
    return out


def run(draws=999) -> dict:
    pu, xu = panel("unit"), exposure("unit")
    ps, xs = panel("submajor"), exposure("submajor")
    T = {}
    e, es = fit(pu, xu, "log_emp", 0.01, draws=draws)
    T["H1"] = {"main": e["E"], "event_study": es}
    e, _ = fit(ps, xs, "log_emp", 0.01, draws=draws, events=False)
    T["H1"]["submajor"] = e["E"]
    e, es = fit(ps, xs, "log_emp_1524", 0.02, minus="log_emp_35plus", draws=draws)
    T["H2"] = {"main": e["E"], "event_study": es}
    e, _ = fit(pu, xu, "log_ads", 0.01, terms=("E", "M", "EM"), moderator="entry", draws=draws, events=False)
    T["H2b"] = {"main": e["EM"], "terms": e}
    e, _ = fit(pu, xu, "log_emp", 0.01, terms=("E", "A"), draws=draws, events=False)
    T["H3"] = {"automation": e["E"], "augmentation": e["A"]}
    e, es = fit(pu, xu, "log_ads", 0.01, draws=draws)
    T["H4"] = {"ads": e["E"], "employment": T["H1"]["main"], "event_study_ads": es,
               "local_projections": "not run: only needed if the ads effect is Supported"}
    e, es = fit(pu, xu, "log_hours_pc", 0.005, direction=0, draws=draws)
    T["H5"] = {"main": e["E"], "event_study": es}
    e, _ = fit(pu, xu, "log_hours_pc", 0.005, direction=0, terms=("E", "A"), draws=draws, events=False)
    T["H5"]["both_doses"] = e
    e, _ = fit(pu, xu, "log_emp", 0.01, placebo=True, draws=draws)
    T["H6"] = {"fake_break": e["E"]}
    e, _ = fit(pu, xu[xu["automation"] < 0.15], "log_emp", 0.01, draws=draws, events=False)
    T["H6"]["low_exposure"] = e["E"]
    e, es = fit(pu, xu, "log_emp", 0.02, dose="jsa", group_fe=False, draws=draws)
    T["S1"] = {"main": e["E"], "event_study": es}
    e, _ = fit(pu, xu, "log_ads", 0.02, dose="jsa", group_fe=False, draws=draws, events=False)
    T["S1"]["ads"] = e["E"]

    v = {k: T[k]["main"]["verdict"] for k in ("H1", "H2", "H2b", "H5", "S1")}
    a, au = T["H3"]["automation"], T["H3"]["augmentation"]
    v["H3"] = "Supported" if a["verdict"] == "Supported" and au["verdict"] == "Rejected" else "Inconclusive"
    ads = T["H4"]["ads"]
    if ads["verdict"] == "Rejected":
        v["H4"] = "Rejected"
    elif ads["verdict"] == "Supported" and ads["beta"] <= 2 * min(T["H1"]["main"]["beta"], 0):
        v["H4"] = "Supported (lead not yet tested)"
    else:
        v["H4"] = "Inconclusive"
    v["H6"] = T["H6"]["fake_break"]["verdict"]
    return {"spec": SPEC, "run_date": dt.date.today().isoformat(), "draws": draws, "seed": 20261220,
            "units": {"unit_groups": int(T["H1"]["main"]["n_occ"]), "submajor_groups": int(T["H1"]["submajor"]["n_occ"])},
            "verdicts": v,
            "holm_H1_H5": holm({"H1": T["H1"]["main"]["p_boot"], "H2": T["H2"]["main"]["p_boot"],
                                "H3": T["H3"]["automation"]["p_boot"], "H4": ads["p_boot"], "H5": T["H5"]["main"]["p_boot"]}),
            "tests": T}


# ---------------------------------------------------------------- summaries

def pc(x):
    return f"{100 * x:+.1f}%".replace("-", "\u2212")


def rng(e, k=1.0):
    return f"95% range {pc(k * e['ci95'][0])} to {pc(k * e['ci95'][1])}"


def summaries(R: dict) -> dict:
    T, v = R["tests"], R["verdicts"]
    m, s = T["H1"]["main"], T["H1"]["submajor"]
    s1 = T["S1"]["main"]
    out = {
        "H1": (f"Employment {pc(m['beta'])} per step up in automation exposure (one SD) against each occupation's "
               f"pre-2020 path ({rng(m)}, {m['n_occ']} occupations). Sub-major groups: {pc(s['beta'])} ({rng(s)}). "
               f"Secondary check S1, JSA's five expected losers against its five expected gainers: {pc(s1['beta'])} "
               f"({rng(s1)}), {v['S1'].lower()}."),
        "H2": (f"Young (15 to 24) minus 35-and-over gap {pc(T['H2']['main']['beta'])} per SD ({rng(T['H2']['main'])}, "
               f"43 sub-major groups). Secondary check H2b, job ads in exposed occupations that hire many beginners: "
               f"{pc(T['H2b']['main']['beta'])} ({rng(T['H2b']['main'])}), {v['H2b'].lower()}."),
        "H3": (f"Automation {pc(T['H3']['automation']['beta'])} ({rng(T['H3']['automation'])}); augmentation "
               f"{pc(T['H3']['augmentation']['beta'])} ({rng(T['H3']['augmentation'])}), both in one model. "
               "H3 needs automation clearly negative and augmentation clearly within 1% of zero."),
        "H4": (f"Job ads {pc(T['H4']['ads']['beta'])} per SD ({rng(T['H4']['ads'])}) against employment "
               f"{pc(m['beta'])} ({rng(m)})."),
        "H5": f"Hours per worker {pc(T['H5']['main']['beta'])} per SD ({rng(T['H5']['main'])}), tested for a change either way.",
        "H6": (f"Fake break at 2018 Q4: {pc(T['H6']['fake_break']['beta'])} ({rng(T['H6']['fake_break'])}); "
               f"jobs AI barely touches: {pc(T['H6']['low_exposure']['beta'])} ({rng(T['H6']['low_exposure'])}). "
               "For this check, Rejected is the good outcome: it means the placebo found no effect."),
    }
    return out


def write(R: dict, path: str):
    with open(path, encoding="utf-8") as fh:
        d = json.load(fh)
    s = summaries(R)
    for h in d["hypotheses"]:
        if h["id"] in s:
            verdict = R["verdicts"][h["id"]].split(" ")[0].lower()
            h["result"] = {"verdict": verdict, "estimate": s[h["id"]], "date": R["run_date"],
                           "details": "analysis/results/hypotheses-v1.json"}
    d["updated"] = R["run_date"]
    with open(path, "w", encoding="utf-8") as fh:
        json.dump(d, fh, indent=2, ensure_ascii=False)
        fh.write("\n")


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--out", default=os.path.join(ROOT, "analysis", "results", "hypotheses-v1.json"))
    ap.add_argument("--write", action="store_true", help="Record the verdicts in data/hypotheses.json")
    ap.add_argument("--draws", type=int, default=999)
    a = ap.parse_args(argv)
    R = run(a.draws)
    os.makedirs(os.path.dirname(a.out), exist_ok=True)
    with open(a.out, "w", encoding="utf-8") as fh:
        json.dump(R, fh, indent=1, default=float)
        fh.write("\n")
    if a.write:
        write(R, os.path.join(ROOT, "data", "hypotheses.json"))
    print(json.dumps({"verdicts": R["verdicts"], "holm_H1_H5": R["holm_H1_H5"], "summaries": summaries(R)}, indent=1, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
