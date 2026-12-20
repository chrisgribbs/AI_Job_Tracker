# Pre-registration: exposure-gradient test of AI's effect on Australian employment

Draft for filing on the Open Science Framework (OSF). Status: **not yet filed**. It must be filed, with this file and `analysis/` frozen at a tagged commit, **before any post-2022 occupation outcome data is downloaded or opened**. Once filed, the OSF link and its timestamp go at the top of this file and on the tracker's methodology page.

**Disclosure.** The occupation outcome files (ABS EQ08 employment and hours by unit group to February 2026, and the JSA Internet Vacancy Index by occupation) were added to `data/history/` by the v0.9.1 data work, and the tracker's descriptive trend view (method 2.1, step 1) can display them. So this cannot be a pre-registration made blind to the post-2022 data. What it can do, and what it fixes, is the model, the hypotheses, the verdict rules and the code **before any of the tests below is run**. Filing should say so plainly. Only pre-2020 data was used to measure noise for the power check (section 7).

The hypotheses are the ones in [`data/hypotheses.json`](../data/hypotheses.json) (H1 to H7). This document fixes how they are tested. Any change after filing is reported as a deviation, with results shown both ways.

## 1. Question

Since ChatGPT's release (30 November 2022), have Australian occupations more exposed to generative-AI automation done worse than less exposed occupations, relative to each occupation's own pre-2020 path?

## 2. Data

| Input | Source | Status at filing |
|---|---|---|
| Exposure (treatment dose) | Jobs and Skills Australia, Generative AI Capacity Study, automation and augmentation scores for 357 ANZSCO v1.3 unit groups (`data/occupations.json`) | In the repository |
| Employment and hours by unit group | ABS Labour Force, Detailed, EQ08 (ANZSCO unit groups), Feb 2014 to Feb 2026, quarterly (`data/history/abs_eq08_*.csv`) | In the repository (v0.9.1). The last unit-group release: after the 2026 modernisation the ABS publishes occupation by OSCA major group only |
| Age split (H2) | ABS Labour Force, Detailed, occupation by age (sub-major groups), or TableBuilder | Not downloaded |
| Job ads | JSA Internet Vacancy Index by ANZSCO 4-digit occupation, monthly (`data/history/jsa_ivi_ads.csv`) | In the repository (v0.9.1) |
| ANZSCO to OSCA mapping | ABS correspondence | Needed only to extend past February 2026 |
| Business cycle | ABS seasonally adjusted unemployment rate, quarterly average | Public; aggregate only |
| Weights | 2021 employment by occupation (ABS Census or LFS four-quarter average 2021) | Not downloaded |

Before filing, no model in this document may be run on data after 2019 Q4. Run `python -I analysis/gradient.py fit --history --panel data/history/abs_eq08_employment.csv --outcome log_emp` only after the filing is timestamped.

## 3. Sample and exclusions (fixed now)

- Unit: ANZSCO unit group by quarter, 2014 Q1 to 2026 Q1 (EQ08 mid-quarter months mapped to quarters). Extending past 2026 Q1 needs the OSCA mapping and is a separate, later registration.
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
| H3 | log employment, both doses in one model; augmentation judged two-sided | `fit --outcome log_emp --both-doses` |
| H4 | log IVI job ads, then local projections of employment on lagged ads | `fit --outcome log_ads` |
| H5 | log hours per employed person, two-sided, both doses reported | `fit --outcome log_hours_pc --sesoi 0.005 --two-sided --both-doses` |
| H6 | H1 with a fake break at 2018 Q4, data to 2019 Q4, trend window 2014 Q1–2016 Q4; and H1 on occupations with exposure below 0.15 | `fit --outcome log_emp --placebo`; `fit --outcome log_emp --below 0.15` |
| H2b (secondary) | log IVI job ads; the exposure x post x entry-level share term (JSA's entry-level share of each occupation's ads, standardised; occupations without it are dropped) | `fit --history --panel data/history/jsa_ivi_ads.csv --outcome log_ads --moderator entry` |
| S1 (secondary) | log employment and log ads; JSA's five scenario "losers" (minor groups 531, 542, 551, 225, 261) against its five "gainers" (811, 254, 132, 821, 431), 41 unit groups, quarter fixed effects instead of major group x quarter (the two sets sit mostly in different major groups); SESOI 2% | `fit --outcome log_emp --jsa-groups --sesoi 0.02` |
| H7 | Descriptive only: exposure of occupations named in counted events against the employment-weighted mean | Not run until 30 counted events |

## 5. Verdicts (fixed now)

- **Supported**: the 95% interval excludes zero in the stated direction and the point estimate reaches the smallest effect worth detecting (SESOI).
- **Rejected**: the 90% interval lies entirely inside ± SESOI (equivalence test).
- **Inconclusive**: anything else.
- Only 20 occupations have automation exposure below 0.15, so the low-exposure placebo has little power. H6 rests mainly on the fake 2018 Q4 break; the low-exposure run is reported beside it.
- H5 is two-sided: Supported if the 95% interval excludes zero either way and the estimate reaches ±0.5%. Both directions are plausible (JSA 2025 expects fewer hours in some jobs and overwork for some highly skilled workers).
- H2b and S1 are secondary: reported with their verdicts, outside the Holm family, and never used to change a main verdict.
- H1 to H5 are Holm-corrected as a family. H6 must come out Rejected, or H1 to H5 are reported as not credible whatever their estimates.

## 6. Robustness (reported, never used to change the main verdict)

1. Synthetic difference-in-differences, top against bottom exposure quintile.
2. Honest DiD bounds (Rambachan and Roth 2023): the breakdown value of the pre-trend violation that would overturn H1.
3. The ILO 2025 refined exposure index in place of JSA's. A finding is claimed only where both agree in sign and significance.
4. Exposure interacted with post for the share working from home, share with a degree, share female, and the interest-rate sensitivity of the main industry.
5. Leave one major group out, in turn, and all ICT occupations out.

## 7. Power (simulated before filing)

Simulated on the 357 real JSA exposure scores: occupation-specific levels and trends, AR(1) noise (persistence 0.5), major-group shocks, the true effect switched on at 2022 Q4, 40 runs per cell, 199 bootstrap draws. `sigma` is the quarterly SD of an occupation's log employment around its own trend.

**Measured on 2014 Q1 to 2019 Q4 only** (EQ08, 357 unit groups with an exposure score; `python -I analysis/gradient.py sigma --history data/history/abs_eq08_employment.csv`): median 0.17, employment-weighted mean 0.11, 10th to 90th percentile 0.08 to 0.37. That is at the noisy end of the table below.

| Noise (sigma) | True effect −1%/SD: Supported | True effect −2%/SD: Supported | No effect: Supported (false positive) | No effect: Rejected |
|---|---|---|---|---|
| 0.02 | 45% | not run | 0% | 100% |
| 0.05 | 45% | 100% | 5% | 28% |
| 0.10 | 20% | 48% | 5% | 0% |
| 0.15 | 18% | 25% | 5% | 0% |

What this shows:

- The false-positive rate holds at the nominal 5%, so the bootstrap is calibrated.
- **A true effect exactly at the SESOI can be Supported at most about half the time**, because the rule asks the point estimate itself to reach the SESOI. That is a property of the rule, not of the data.
- At the measured noise (0.11 weighted, 0.17 median), unit-group H1 would most likely come out Inconclusive even if the true effect were twice the SESOI: about 20 to 50% power at −2%, under 20% at −1%. Small Labour Force cells cause this, not the model.

**Added 20 December 2026, after comparing the design with JSA's *Our Gen AI Transition* (2025).** All runs below use pre-2020 noise and simulated panels only.

*Sub-major groups.* Aggregating EQ08 to the 43 sub-major groups (unit-group levels summed, exposure weighted by 2014–2019 employment) lowers the noise to a median of 0.049 (employment) and 0.055 (hours) (`sigma --level submajor`). But with only 43 units and major-group x quarter fixed effects, power falls rather than rises (`power --level submajor`, 40 runs):

| Specification | Measured sigma | True effect −1%/SD: Supported | True effect −2%/SD: Supported | No effect: Supported |
|---|---|---|---|---|
| Unit groups (357) | 0.11 | 20% | 43% | 5% |
| Sub-major groups (43) | 0.05 | 5% | 13% | 0% |
| Sub-major groups (43) | 0.03 | 10% | 33% | 0% |

So unit groups stay the main specification for H1, H3 and H5, and sub-major groups become a robustness check. This reverses recommendation 2 below.

*H3.* Across the 357 occupations, automation and augmentation exposure correlate at 0.73 (0.80 across sub-major groups, 0.74 among occupations with automation below 0.5, so restricting the sample does not help). With both in one model at sigma 0.11 (`power --both-doses`, 40 runs), automation alone is Supported in 10% of runs at a true −1% effect and 23% at −2%, and the augmentation term is never inside ±1% (Rejected 0%), so H3 as a whole was Supported in **0 of 40 runs** at either size. H3 is kept as stated and will be reported, but it is expected to be Inconclusive at this noise.

*S1.* On 41 unit groups at sigma 0.11, a true gap of 3% is Supported in 30% of 30 simulated runs, and a gap of 5% in 37%.

Decisions to make before filing (owner: Chris):

1. Keep the rule, or change "Supported" to "the 95% interval excludes zero in the stated direction", with the SESOI used only for the equivalence test. The second is the more common convention and has about twice the power at the SESOI.
2. *(Superseded 20 December 2026: see above. Sub-major groups lose power, so unit groups stay the main specification.)* The measured sigma is above 0.08, so the recommendation was to make **sub-major groups** (about 40 units, aggregated from EQ08, exposure employment-weighted within each group) the main specification for H1, H3 and H5, with unit groups as the robustness check. Job ads (H4) are far less noisy at unit-group level and can stay there. Re-run the power check at sub-major-group noise before filing.

## 8. What is published

Every estimate, interval and verdict, including nulls and inconclusives; the event-study charts; the code at the frozen commit; the exact ABS and JSA release dates used; and every deviation from this document, with both results.

## 9. Filing checklist

- [x] Estimate sigma on 2014–2019 data only (done 20 Dec 2026: median 0.17, weighted 0.11).
- [x] Aggregate EQ08 to sub-major groups, measure sigma there, and re-run section 7 (done 20 Dec 2026: sigma 0.049; power lower than unit groups, so unit groups stay the main specification).
- [ ] Decide question 1 in section 7 and update this file.
- [ ] Tag the commit (for example `prereg-v1`).
- [ ] File on OSF (osf.io, "OSF Preregistration" template), attaching this file and the tagged code.
- [ ] Put the OSF link and timestamp at the top of this file and on the methodology page.
- [ ] Only then download the occupation tables.
