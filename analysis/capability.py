"""Frontier AI capability series for test H8 (docs/PREREGISTRATION.md section 14).

The capability measure is METR's 50% task-completion time horizon: the
length of task, measured by how long it takes a skilled human, that a model
completes alone with 50% success. METR publishes the raw run data
(github.com/METR/eval-analysis-public). This script recomputes every
model's horizon from those raw runs with METR's own method, so no number in
the series is copied by hand:

    P(success) = 1 / (1 + exp(-(a + b * log2(human_minutes))))
    p50 horizon = 2 ** (-a / b) minutes

fitted by weighted logistic regression on the binarised score, with METR's
diversity weights (each run 1 / (runs in task x sqrt(tasks in family)),
normalised to sum to 1 per model) and METR's regularisation (1e-5, which is
almost none). Results match METR's published headline figures closely; the
comparison is in data/capability.json.

The frontier at a quarter is the longest horizon among models publicly
released before the first day of that quarter (release dates from METR's
data/external/release_dates.yaml). It is a running maximum, so it never
falls. Two METR task suites exist: v1.1 (the current one, models from
GPT-4, March 2023, to February 2026) and v1.0 (models from GPT-2, 2019, to
November 2025). The main series follows METR's own stitching: every model
measured on v1.1 uses its v1.1 horizon, and the models released before the
first v1.1 model (GPT-2, GPT-3 and GPT-3.5) use their v1.0 horizon rescaled
to v1.1 by the median log2 ratio of the models measured on both suites.
Models measured only on v1.0 after March 2023 are left out of the main
series, so a noisier suite never sets the frontier; the v1.0-only series is
kept as a check.

    python -I analysis/capability.py build --th10 <runs.jsonl> --th11 <runs.jsonl> --dates <release_dates.yaml>
    python -I analysis/capability.py series

The raw run files are not stored in this repository (about 40 MB, and the
METR repository states no licence). The per-model horizons computed from
them are stored in data/history/metr_horizons.csv with the source commit.

Needs numpy and pandas.
"""

from __future__ import annotations

import argparse
import json
import math
import os
import re
import sys

import numpy as np
import pandas as pd

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
HORIZONS = os.path.join(ROOT, "data", "history", "metr_horizons.csv")
ECI = os.path.join(ROOT, "data", "history", "epoch_eci.csv")
ECI_SOURCE = {
    "url": "https://epoch.ai/data/eci_scores.csv",
    "documentation": "https://epoch.ai/data/eci-documentation",
    "licence": "CC BY (Epoch AI)",
    "downloaded": "2026-12-21",
    "sha256": "3511c74a8be07363ea2d18f0a00c35e382115a4fee991c4e317674549042dbb8",
    "note": "Columns kept: model, release date, ECI and its interval, organisation. Rows without a date or score dropped.",
}
SOURCE = {
    "repository": "https://github.com/METR/eval-analysis-public",
    "commit": "52cb829c7a2efb2d659285c4b1768d191d97f8d2",
    "files": {
        "v1.0": "reports/time-horizon-1-0/data/raw/runs.jsonl",
        "v1.1": "reports/time-horizon-1-1/data/raw/runs.jsonl",
        "release_dates": "data/external/release_dates.yaml",
    },
    "sha256": {
        "v1.0": "f489d11728909937dad99ba1ed2d7c40efe12a766891e67dbc7c2486a3311236",
        "v1.1": "609f904f4b6ae32129388da89d036e00bac511ad94223d2be1e58fc2b45b55cd",
    },
    "method": "Kwa, West, Becker et al. (2025), Measuring AI Ability to Complete Long Tasks, arXiv:2503.14499",
}
REGULARISATION = 1e-5


# ------------------------------------------------------------------ fitting

def logistic_fit(x: np.ndarray, y: np.ndarray, w: np.ndarray, reg: float = REGULARISATION):
    """Weighted logistic regression of y (0/1) on x, by Newton's method.

    Minimises sum(w * logloss) + reg/2 * b**2 (the intercept is not
    penalised), which is what scikit-learn's LogisticRegression(C=1/reg)
    minimises when the weights sum to 1, as in METR's code."""
    a, b = 0.0, 0.0
    for _ in range(100):
        z = a + b * x
        p = 1 / (1 + np.exp(-z))
        r = w * (p - y)
        g = np.array([r.sum(), (r * x).sum() + reg * b])
        h = w * p * (1 - p)
        H = np.array([[h.sum(), (h * x).sum()], [(h * x).sum(), (h * x * x).sum() + reg]])
        step = np.linalg.solve(H, g)
        a, b = a - step[0], b - step[1]
        if np.max(np.abs(step)) < 1e-10:
            break
    return a, b


def diversity_weights(runs: pd.DataFrame) -> pd.Series:
    """METR's invsqrt_task_weight for one model's runs, normalised to sum to 1."""
    per_task = runs.groupby("task_id")["task_id"].transform("count")
    fam_size = runs.groupby("task_family")["task_id"].transform("nunique")
    w = 1.0 / (per_task * np.sqrt(fam_size))
    return w / w.sum()


def horizons(runs_path: str, suite: str, dates: dict) -> pd.DataFrame:
    rows = []
    runs = pd.read_json(runs_path, lines=True)
    runs = runs[runs["alias"] != "human"]
    for alias, r in runs.groupby("alias"):
        r = r.dropna(subset=["score_binarized", "human_minutes"])
        r = r[r["human_minutes"] > 0]
        w = diversity_weights(r).to_numpy(float)
        a, b = logistic_fit(np.log2(r["human_minutes"].to_numpy(float)), r["score_binarized"].to_numpy(float), w)
        p50 = 2 ** (-a / b) if b < 0 else float("nan")
        p80 = 2 ** ((math.log(0.8 / 0.2) - a) / b) if b < 0 else float("nan")
        rows.append({"suite": suite, "model": alias, "release_date": dates.get(alias, ""),
                     "p50_minutes": round(p50, 4), "p80_minutes": round(p80, 4),
                     "slope": round(b, 5), "runs": len(r), "tasks": r["task_id"].nunique()})
    return pd.DataFrame(rows)


def read_dates(path: str) -> dict:
    """The flat 'name: YYYY-MM-DD' entries under 'date:' in METR's release_dates.yaml."""
    out = {}
    with open(path, encoding="utf-8") as fh:
        for line in fh:
            m = re.match(r"\s+(.+?):\s*(\d{4}-\d{2}-\d{2})\s*$", line)
            if m:
                out[m.group(1).strip().strip('"')] = m.group(2)
    return out


# ------------------------------------------------------------------ frontier

def load_horizons(path: str = HORIZONS) -> pd.DataFrame:
    h = pd.read_csv(path)
    h = h[h["release_date"].notna() & (h["release_date"] != "") & h["p50_minutes"].notna()]
    h["release"] = pd.to_datetime(h["release_date"])
    return h


def splice_factor(h: pd.DataFrame) -> float:
    """Median log2(v1.1 / v1.0) horizon over models measured on both suites.
    v1.1 names carry an ' (Inspect)' suffix for some models; it is removed to match."""
    a = h[h["suite"] == "v1.0"].set_index("model")["p50_minutes"]
    b = h[h["suite"] == "v1.1"].copy()
    b["base"] = b["model"].str.replace(r" \(Inspect\)$", "", regex=True)
    b = b.drop_duplicates("base").set_index("base")["p50_minutes"]
    common = a.index.intersection(b.index)
    return float(np.median(np.log2(b[common] / a[common]))), list(common)


def spliced_pool(h: pd.DataFrame) -> pd.DataFrame:
    """v1.1 models, plus v1.0 models released before the first v1.1 model,
    rescaled to v1.1 (METR's stitching for pre-2023 models). Column l2 is
    log2 of the p50 horizon in minutes."""
    k, _ = splice_factor(h)
    b = h[h["suite"] == "v1.1"].assign(l2=lambda d: np.log2(d["p50_minutes"]))
    first = b["release"].min()
    a = h[(h["suite"] == "v1.0") & (h["release"] < first)].assign(l2=lambda d: np.log2(d["p50_minutes"]) + k)
    return pd.concat([a, b])


def frontier(quarters, h: pd.DataFrame | None = None, suite: str = "spliced") -> pd.Series:
    """log2 of the frontier p50 horizon (minutes) at the start of each quarter.

    suite "v1.1": v1.1 models only (NaN before the first v1.1 model);
    "v1.0": v1.0 models only; "spliced" (main series): v1.1 models plus v1.0
    models rescaled by the splice factor, frontier over both."""
    h = load_horizons() if h is None else h
    if suite == "spliced":
        pool = spliced_pool(h)
    else:
        pool = h[h["suite"] == suite].assign(l2=lambda d: np.log2(d["p50_minutes"]))
    out = {}
    for q in quarters:
        start = pd.Period(q, freq="Q").start_time
        avail = pool[pool["release"] < start]
        out[q] = float(avail["l2"].max()) if len(avail) else float("nan")
    return pd.Series(out)


def frontier_models(quarters, h: pd.DataFrame | None = None) -> dict:
    """Which model sets the spliced frontier at each quarter (for the published table)."""
    h = load_horizons() if h is None else h
    pool = spliced_pool(h)
    out = {}
    for q in quarters:
        avail = pool[pool["release"] < pd.Period(q, freq="Q").start_time]
        if len(avail):
            r = avail.loc[avail["l2"].idxmax()]
            out[q] = {"model": r["model"], "suite": r["suite"], "p50_minutes": round(2 ** r["l2"], 2)}
    return out


def eci_frontier(quarters, path: str = ECI) -> pd.Series:
    """Epoch Capabilities Index of the best model released before the first
    day of each quarter (NaN before the first model in the file, February 2023)."""
    e = pd.read_csv(path)
    e["release"] = pd.to_datetime(e["release_date"])
    out = {}
    for q in quarters:
        avail = e[e["release"] < pd.Period(q, freq="Q").start_time]
        out[q] = float(avail["eci"].max()) if len(avail) else float("nan")
    return pd.Series(out)


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    b = sub.add_parser("build", help="Recompute every model's horizon from METR's raw runs")
    b.add_argument("--th10", required=True)
    b.add_argument("--th11", required=True)
    b.add_argument("--dates", required=True)
    b.add_argument("--out", default=HORIZONS)
    s = sub.add_parser("series", help="Print the quarterly frontier series")
    s.add_argument("--start", default="2019Q1")
    s.add_argument("--end", default="2026Q4")
    a = ap.parse_args(argv)
    if a.cmd == "build":
        dates = read_dates(a.dates)
        h = pd.concat([horizons(a.th10, "v1.0", dates), horizons(a.th11, "v1.1", dates)], ignore_index=True)
        h = h.sort_values(["suite", "release_date", "model"])
        h.to_csv(a.out, index=False)
        print(h.to_string(index=False))
        return 0
    qs = [str(p) for p in pd.period_range(a.start, a.end, freq="Q")]
    h = load_horizons()
    k, common = splice_factor(h)
    out = {"splice_log2_factor": k, "splice_models": common,
           "spliced": frontier(qs, h).round(4).to_dict(), "v1.0": frontier(qs, h, "v1.0").round(4).to_dict(),
           "v1.1": frontier(qs, h, "v1.1").round(4).to_dict(), "models": frontier_models(qs, h)}
    print(json.dumps(out, indent=1, default=str))
    return 0


if __name__ == "__main__":
    sys.exit(main())
