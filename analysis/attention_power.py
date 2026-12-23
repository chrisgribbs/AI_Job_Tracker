"""Power check for the media-attention check (PREREGISTRATION.md section 17).

Uses made-up data only. No news counts were collected or read to write it.
Run from the repository root: python -I analysis/attention_power.py
"""
import numpy as np

REPS = 1500
# Critical value for the estimate over its standard error. The usual value of
# about 2.0 gave too many false alarms with this few months, so it is stricter.
CRITICAL = 2.2
# Assumed share of rounds where someone other than the employer raises AI, by
# year from 2023. 2025 and 2026 are close to the 24 December 2026 feed; the
# earlier and later years are guesses.
YEAR_BASE = np.array([0.08, 0.15, 0.25, 0.30, 0.32, 0.32, 0.32, 0.32])
GROUP_SHARE = [0.33, 0.20, 0.47]        # ABC News, specialist press, all others
GROUP_SHIFT = np.array([-0.10, 0.15, 0.03])
SIZE_SHARE = [0.25, 0.30, 0.30, 0.15]   # unknown, under 100, 100 to 499, 500 or more


def one_run(rng, past, current, new, new_months, effect):
    """Return the estimate over its month-clustered standard error."""
    months = 48 + new_months
    n = past + current + new
    # News attention drifts, so nearby months are alike, and it rises over time.
    attention = np.zeros(months)
    shocks = rng.normal(size=months)
    for i in range(months):
        attention[i] = (0.6 * attention[i - 1] if i else 0) + shocks[i]
    attention += 0.05 * np.arange(months)
    # 2023 to 2024 from the backward search, 2025 to 2026 logged, then new ones.
    rate = np.concatenate([np.full(24, past / 24), np.full(24, current / 24),
                           np.full(new_months, new / max(new_months, 1))])
    rate = rate * rng.gamma(2, 0.5, months)     # rounds bunch in some months
    month = rng.choice(months, n, p=rate / rate.sum())
    score = attention[month] + rng.normal(scale=0.3, size=n)
    year = month // 12
    years = np.unique(year)
    high = np.zeros(n)
    for k in years:
        high[year == k] = score[year == k] > np.median(score[year == k])
    group = rng.choice(3, n, p=GROUP_SHARE)
    size = rng.choice(4, n, p=SIZE_SHARE)
    chance = np.clip(YEAR_BASE[year] + GROUP_SHIFT[group], 0.01, 1) + effect * high
    raised = (rng.random(n) < chance).astype(float)
    x = np.column_stack(
        [np.ones(n), high, group == 1, group == 2, size == 1, size == 2, size == 3]
        + [year == k for k in years[1:]]
    ).astype(float)
    bread = np.linalg.pinv(x.T @ x)
    beta = bread @ x.T @ raised
    scores = np.zeros((months, x.shape[1]))
    np.add.at(scores, month, (raised - x @ beta)[:, None] * x)
    g = len(np.unique(month))
    cov = bread @ (scores.T @ scores) @ bread * g / (g - 1) * (n - 1) / (n - x.shape[1])
    return beta[1] / np.sqrt(cov[1, 1])


def detected(case, effect, seed=20261224):
    rng = np.random.default_rng(seed)
    return np.mean([abs(one_run(rng, *case, effect)) > CRITICAL for _ in range(REPS)])


if __name__ == "__main__":
    print("past  logged  new  months  total  no effect  +15 points  +20 points")
    for case in ((0, 102, 0, 0), (70, 102, 0, 0), (120, 102, 0, 0), (120, 102, 50, 12),
                 (70, 102, 100, 24), (120, 102, 100, 24), (0, 102, 200, 48)):
        past, logged, new, months = case
        print(f"{past:4d}  {logged:6d}  {new:3d}  {months:6d}  {sum(case[:3]):5d}  "
              + "  ".join(f"{detected(case, e):9.0%}" for e in (0, 0.15, 0.20)))
