# Pre-registration: exposure-gradient test of AI's effect on Australian employment

Draft for filing on the Open Science Framework (OSF). Status: **not yet filed**. It must be filed, with this file and `analysis/` frozen at a tagged commit, **before any post-2022 occupation outcome data is downloaded or opened**. Once filed, the OSF link and its timestamp go at the top of this file and on the tracker's methodology page.

The hypotheses are the ones in [`data/hypotheses.json`](../data/hypotheses.json) (H1 to H7). This document fixes how they are tested. Any change after filing is reported as a deviation, with results shown both ways.

## 1. Question

Since ChatGPT's release (30 November 2022), have Australian occupations more exposed to generative-AI automation done worse than less exposed occupations, relative to each occupation's own pre-2020 path?

## 2. Data

| Input | Source | Status at filing |
|---|---|---|
| Exposure (treatment dose) | Jobs and Skills Australia, Generative AI Capacity Study, automation and augmentation scores for 357 ANZSCO v1.3 unit groups (`data/occupations.json`) | In the repository |
| Employment, hours, age split | ABS Labour Force, Australia, Detailed: occupation tables (OSCA, back-cast to 2014) | Not downloaded |
| Job ads | JSA Internet Vacancy Index by occupation | Not downloaded |
| ANZSCO to OSCA mapping | ABS correspondence | Not downloaded |
| Business cycle | ABS seasonally adjusted unemployment rate, quarterly average | Public; aggregate only |
| Weights | 2021 employment by occupation (ABS Census or LFS four-quarter average 2021) | Not downloaded |

Before filing, only the exposure scores and the aggregate unemployment rate may be opened. The occupation tables may be downloaded after filing.

## 3. Sample and exclusions (fixed now)

- Unit: occupation (unit group after mapping) by quarter, 2014 Q1 to the latest quarter at the time of the run.
- COVID quarters 2020 Q2 to 2021 Q4 are dropped.
- Occupations with fewer than 7 pre-period quarters with data are dropped (they cannot support a trend and a cycle term).
- Split and merged occupations between ANZSCO and OSCA are flagged. The main result uses all occupations. A sensitivity run drops the flagged ones. Both are published.
- Age-split analyses (H2) use ANZSCO sub-major groups, because unit-group age cells are too noisy.

## 4. Model (implemented in `analysis/gradient.py`)

Step 1, for each occupation, on 2014 Q1 to 2019 Q4 only: fit `y = a + l*t + d*cycle`, extrapolate to every quarter and subtract. Each occupation is judged against its own pre-COVID path and its own response to the business cycle.

Step 2, on the detrended outcome:

```
y~_ot = alpha_o + gamma_(major group, quarter) + beta * E_o * Post_t + u_ot
```

- `E_o`: JSA automation exposure, standardised to mean 0 and SD 1, employment-weighted.
- `Post_t`: 1 from 2022 Q4.
- Weights: 2021 employment shares. An unweighted run is published alongside.
- Inference: standard errors clustered by occupation; wild cluster bootstrap-t, Rademacher weights, null imposed, 999 draws, seed 20261220. The 95% and 90% intervals come from the bootstrap distribution of |t|.
- Event study: the same model with exposure interacted with year bins relative to 2022 Q3 (the year before omitted), published as a chart for every outcome.

| Hypothesis | Outcome | Command |
|---|---|---|
| H1 | log employment | `fit --outcome log_emp` |
| H2 | log employment, ages 15–24 minus 35+ (triple difference) | `fit --outcome log_emp_1524 --minus log_emp_35plus` |
| H3 | log employment, both doses in one model | `fit --outcome log_emp --both-doses` |
| H4 | log IVI job ads, then local projections of employment on lagged ads | `fit --outcome log_ads` |
| H5 | log hours per employed person | `fit --outcome log_hours_pc --sesoi 0.005` |
| H6 | H1 with a fake break at 2018 Q4, data to 2019 Q4, trend window 2014 Q1–2016 Q4; and H1 on occupations with exposure below 0.15 | `fit --outcome log_emp --placebo`; `fit --outcome log_emp --below 0.15` |
| H7 | Descriptive only: exposure of occupations named in counted events against the employment-weighted mean | Not run until 30 counted events |

## 5. Verdicts (fixed now)

- **Supported**: the 95% interval excludes zero in the stated direction and the point estimate reaches the smallest effect worth detecting (SESOI).
- **Rejected**: the 90% interval lies entirely inside ± SESOI (equivalence test).
- **Inconclusive**: anything else.
- Only 20 occupations have automation exposure below 0.15, so the low-exposure placebo has little power. H6 rests mainly on the fake 2018 Q4 break; the low-exposure run is reported beside it.
- H1 to H5 are Holm-corrected as a family. H6 must come out Rejected, or H1 to H5 are reported as not credible whatever their estimates.

## 6. Robustness (reported, never used to change the main verdict)

1. Synthetic difference-in-differences, top against bottom exposure quintile.
2. Honest DiD bounds (Rambachan and Roth 2023): the breakdown value of the pre-trend violation that would overturn H1.
3. The ILO 2025 refined exposure index in place of JSA's. A finding is claimed only where both agree in sign and significance.
4. Exposure interacted with post for the share working from home, share with a degree, share female, and the interest-rate sensitivity of the main industry.
5. Leave one major group out, in turn, and all ICT occupations out.

## 7. Power (simulated before filing)

Simulated on the 357 real JSA exposure scores: occupation-specific levels and trends, AR(1) noise (persistence 0.5), major-group shocks, the true effect switched on at 2022 Q4, 40 runs per cell, 199 bootstrap draws. `sigma` is the quarterly SD of an occupation's log employment around its trend. The real value is estimated from 2014–2019 data before filing and this table is re-run at it (`python -I analysis/gradient.py power --sigma <estimate>`).

| Noise (sigma) | True effect −1%/SD: Supported | True effect −2%/SD: Supported | No effect: Supported (false positive) | No effect: Rejected |
|---|---|---|---|---|
| 0.02 | 45% | not run | 0% | 100% |
| 0.05 | 45% | 100% | 5% | 28% |
| 0.10 | 20% | 48% | 5% | 0% |
| 0.15 | 18% | 25% | 5% | 0% |

What this shows:

- The false-positive rate holds at the nominal 5%, so the bootstrap is calibrated.
- **A true effect exactly at the SESOI can be Supported at most about half the time**, because the rule asks the point estimate itself to reach the SESOI. That is a property of the rule, not of the data.
- With noisy unit-group data (sigma of 0.10 or more), H1 is likely to come out Inconclusive even if the effect is twice the SESOI. Small Labour Force cells make that plausible.

Decisions to make before filing (owner: Chris):

1. Keep the rule, or change "Supported" to "the 95% interval excludes zero in the stated direction", with the SESOI used only for the equivalence test. The second is the more common convention and has about twice the power at the SESOI.
2. If the measured sigma is above 0.08, run H1 on sub-major groups (about 40 units) with ABS relative standard errors carried into the weights, as the main specification. Unit groups then become the robustness check.

## 8. What is published

Every estimate, interval and verdict, including nulls and inconclusives; the event-study charts; the code at the frozen commit; the exact ABS and JSA release dates used; and every deviation from this document, with both results.

## 9. Filing checklist

- [ ] Estimate sigma on 2014–2019 data only and re-run section 7.
- [ ] Decide the two questions in section 7 and update this file.
- [ ] Tag the commit (for example `prereg-v1`).
- [ ] File on OSF (osf.io, "OSF Preregistration" template), attaching this file and the tagged code.
- [ ] Put the OSF link and timestamp at the top of this file and on the methodology page.
- [ ] Only then download the occupation tables.
