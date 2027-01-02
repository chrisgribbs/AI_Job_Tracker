# Fixed test plan: exposure-gradient test of AI's effect on Australian employment

**Hypotheses fixed on 20 December 2026**, in commit [`c6655ca`](https://github.com/chrisgribbs/ai_job_tracker/commit/c6655ca13be7789c0b7ab78a60f664df6f316a76) on `main` (to be tagged `hypotheses-v1`). That commit holds this file, `data/hypotheses.json` and the code in `analysis/` as they stood before the tests below were run. This is an informal, public date-stamp in the code history, not a formal registration: the plan was not filed with a registry such as the Open Science Framework. The results were added afterwards (section 10).

**Disclosure.** The occupation outcome files (ABS EQ08 employment and hours by unit group to February 2026, and the JSA Internet Vacancy Index by occupation) were added to `data/history/` by the v0.9.1 data work, and the tracker's descriptive trend view (method 2.1, step 1) can display them. So this plan was not written blind to the post-2022 data. What it fixes is the model, the hypotheses, the verdict rules and the code **before any of the tests below was run**. Only pre-2020 data was used to measure noise for the power check (section 7).

The hypotheses are the ones in [`data/hypotheses.json`](../data/hypotheses.json) (H1 to H7). This document fixes how they are tested. Any change after 20 December 2026 is reported as a deviation, with results shown both ways. Where the text dates something by ChatGPT, it means the public release on 30 November 2022 (note added 24 December 2026, section 16).

## 1. Question

Since ChatGPT's release (30 November 2022), have Australian occupations more exposed to generative-AI automation done worse than less exposed occupations, relative to each occupation's own pre-2020 path?

## 2. Data

| Input | Source | Status on 20 Dec 2026 |
|---|---|---|
| Exposure (treatment dose) | Jobs and Skills Australia, Generative AI Capacity Study, automation and augmentation scores for 357 ANZSCO v1.3 unit groups (`data/occupations.json`) | In the repository |
| Employment and hours by unit group | ABS Labour Force, Detailed, EQ08 (ANZSCO unit groups), Feb 2014 to Feb 2026, quarterly (`data/history/abs_eq08_*.csv`) | In the repository (v0.9.1). The last unit-group release: after the 2026 modernisation the ABS publishes occupation by OSCA major group only |
| Age split (H2) | ABS Labour Force, Detailed, EQ07a, employed persons by age and occupation sub-major group, released 26 March 2026 (`data/history/abs_eq07a_employment_1524.csv`, `abs_eq07a_employment_35plus.csv`) | Downloaded for the run, after the plan was fixed |
| Job ads | JSA Internet Vacancy Index by ANZSCO 4-digit occupation, monthly (`data/history/jsa_ivi_ads.csv`) | In the repository (v0.9.1) |
| ANZSCO to OSCA mapping | ABS correspondence | Needed only to extend past February 2026 |
| Business cycle | ABS seasonally adjusted unemployment rate, quarterly average | Public; aggregate only |
| Weights | 2021 employment by occupation: EQ08 four-quarter average for 2021 | Computed from EQ08 |

The business-cycle term uses the ABS seasonally adjusted unemployment rate (LF, M13.3.1599.20.AUS.M), averaged by quarter (`data/history/abs_unemployment_rate.csv`). `python -I analysis/hypotheses.py` builds the panels with these weights and the cycle term and runs every command in section 4.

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

## 7. Power (simulated before the plan was fixed)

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

Decisions recorded before the plan was fixed:

1. *(Not changed before the plan was fixed, so the rule as written applies.)* Keep the rule, or change "Supported" to "the 95% interval excludes zero in the stated direction", with the SESOI used only for the equivalence test. The second is the more common convention and has about twice the power at the SESOI.
2. *(Superseded 20 December 2026: see above. Sub-major groups lose power, so unit groups stay the main specification.)* The measured sigma is above 0.08, so the recommendation was to make **sub-major groups** (about 40 units, aggregated from EQ08, exposure employment-weighted within each group) the main specification for H1, H3 and H5, with unit groups as the robustness check. Job ads (H4) are far less noisy at unit-group level and can stay there. Re-run the power check at sub-major-group noise before filing.

## 8. What is published

Every estimate, interval and verdict, including nulls and inconclusives; the event-study charts; the code at the frozen commit; the exact ABS and JSA release dates used; and every deviation from this document, with both results.

## 9. Record

- [x] Estimate sigma on 2014–2019 data only (done 20 Dec 2026: median 0.17, weighted 0.11).
- [x] Aggregate EQ08 to sub-major groups, measure sigma there, and re-run section 7 (done 20 Dec 2026: sigma 0.049; power lower than unit groups, so unit groups stay the main specification).
- [x] Question 1 in section 7: not changed, so the rule as written applies.
- [x] Fix the plan in a public, dated commit (c6655ca, 20 Dec 2026), instead of an OSF filing.
- [ ] Tag that commit `hypotheses-v1`.
- [x] Run the tests (`python -I analysis/hypotheses.py --write`) and publish every result (section 10).

## 10. Results (run 20 December 2026)

Run with `python -I analysis/hypotheses.py --write` on the files in `data/history/` (EQ08 and EQ07a to February 2026, job ads to November 2026), 999 bootstrap draws, seed 20261220. Every estimate, interval and event study is in [`analysis/results/hypotheses-v1.json`](../analysis/results/hypotheses-v1.json). Effects are per standard deviation of exposure, against each occupation's own 2014–2019 path.

| Test | Estimate | 95% interval | Verdict |
|---|---|---|---|
| H1 employment, 357 unit groups | −3.7% | −8.4% to +1.0% | Inconclusive |
| H1 robustness, 43 sub-major groups | −3.0% | −6.9% to +0.9% | Inconclusive |
| H2 young minus 35+, sub-major groups | +1.5% | −9.7% to +12.7% | Inconclusive |
| H2b entry-level share x exposure, job ads (secondary) | −4.5% | −18.5% to +9.5% | Inconclusive |
| H3 automation (both doses) | −7.1% | −13.2% to −0.9% | Nominal 95% interval excludes zero; not significant after Holm correction (see section 13) |
| H3 augmentation (both doses, two-sided) | +5.7% | +0.3% to +11.2% | Not within ±1% |
| H3 overall | | | Inconclusive |
| H4 job ads, unit groups | −7.3% | −19.0% to +4.3% | Inconclusive |
| H5 hours per worker, two-sided | +0.7% | −0.5% to +1.8% | Inconclusive |
| H6 fake break at 2018 Q4 | +2.7% | −0.8% to +6.2% | Inconclusive |
| H6 low-exposure group (20 occupations) | +2.1% | −4.7% to +8.9% | Inconclusive |
| S1 JSA losers minus gainers, employment (secondary) | +1.7% | −5.9% to +9.3% | Inconclusive |

Holm-adjusted p-values (H1 to H5): H3 0.13, H1 0.54, H4 0.58, H5 0.58, H2 0.79.

What this means:

- No hypothesis reaches a verdict. That matches the power check (section 7): with this much noise, effects of 1 to 2% per SD would usually be missed.
- **H6 did not come out Rejected**, so under section 5 H1 to H5 are reported as not credible whatever their estimates: the fake 2018 break could not be shown to be free of an "effect", so the method may be picking up differences in occupations' paths that have nothing to do with AI.
- The one interval that excludes zero is H3's: holding augmentation fixed, more automation-exposed occupations sit below their path, while holding automation fixed, more augmentation-exposed occupations sit *above* it. That is the opposite of what JSA's scenario model assumes for augmentation. It does not survive the Holm correction, and the H6 caveat applies.
- H4 local projections were not run: the rule needs them only if the ads effect is Supported.

Deviations and notes: none from the commands in section 4. `analysis/hypotheses.py` adds what the plan specifies but the `fit --history` shortcut leaves out (2021 employment weights and the unemployment-rate cycle term). Before c6655ca was merged, a different draft specification from a parallel branch (sub-major groups as the main test) was run once in that branch; its results were not published and were not available to the branch that wrote c6655ca.

## 11. Rules added after the back-test (21 December 2026)

A hindsight back-test of the method ([BACKTEST.md](BACKTEST.md)) found that job-ad gaps of the size seen since 2022 also occurred at fake break dates before AI, that one fake date would have given a false "Supported", and that an early S1 reading reversed within 18 months. Three rules are added for every test run from now on. They are recorded here as a dated amendment to the plan, not applied retrospectively; applied to the results in section 10 they change nothing, because every verdict there is already Inconclusive.

1. **Job ads against the placebo spread.** Every job-ad estimate is reported against the spread of estimates from pre-AI fake breaks (`analysis/backtest.py`; currently −13.3% to +10.7% per SD) as well as its bootstrap interval. A job-ad result is called Supported only if it also lies outside that spread.
2. **Shuffle test.** Every main estimate is published with a shuffled-exposure p-value (exposure permuted within major group, 500 shuffles, seed 20261221) beside the wild cluster bootstrap p-value.
3. **Two-year minimum.** No verdict is published on less than two years (8 quarters) of data after the break.

## 12. Amendment after the literature review (21 December 2026)

A review of 20 peer-reviewed papers ([LITERATURE-REVIEW.md](LITERATURE-REVIEW.md)) found two weaknesses in the model fixed in section 4. This amendment adds checks for both. It is recorded here as a dated deviation, not applied silently: the verdicts in section 10 stand, and every new result is published beside the fixed ones.

**Why.** (1) Model 1 estimates one slope on a continuous exposure score. Callaway, Goodman-Bacon and Sant'Anna (2026, *American Economic Review*) show that a slope like this compares doses causally only under "strong" parallel trends, a stronger assumption than section 4 states. (2) H6 is a pass-or-fail placebo. Roth (2022) shows such pre-tests often have too little power to catch a trend violation that matters, and Rambachan and Roth (2023) give a sensitivity analysis instead. A further limit is noted: exposure varies within occupations (Arntz et al. 2017), so the dose is measured with error, which biases the slope toward zero and adds to the low power in section 7.

**What is added** (`analysis/robustness.py`, results in [`analysis/results/robustness-v1.json`](../analysis/results/robustness-v1.json); run with `python -I analysis/robustness.py`, 999 draws, seed 20261220; tests in `analysis/test_gradient.py`):

1. **Exposure bands.** Occupations are split into five bands holding equal shares of 2021 employment, by automation exposure. Bands 2 to 5 are each compared with band 1 (least exposed), with the same detrending, fixed effects, weights and wild cluster bootstrap as section 4. With no unexposed occupations, each band's estimate is its effect minus band 1's effect.
2. **Sensitivity to broken parallel trends.** The event study's average post-break effect is given a robust 95% interval that allows the exposure gap to drift after the break by up to M times the largest yearly drift seen before 2022, every year (the "relative magnitudes" bound). M = 0 is the usual interval. The breakdown value is the smallest M at which the interval includes zero. This is a simple, conservative version of Rambachan and Roth's method (the usual interval widened by the worst-case drift), so its intervals are wider than theirs.
3. **Event-study average against the pooled estimate.** The pooled model compares 2023–2026 with all of 2014–2019; the event study compares them with the year before the break (2021 Q4 to 2022 Q3, less COVID quarters). A large gap between the two means the difference opened before ChatGPT.

**Results.** Effects per SD of automation exposure unless stated.

| Outcome | Pooled (section 10) | Event-study average after the break, against the year before it | Pre-2020 years against the year before the break | Most exposed fifth against least exposed fifth | Interval at M = 1 |
| --- | --- | --- | --- | --- | --- |
| H1 employment | −3.7% | −0.3% (−3.6% to +3.0%) | +4.0% | −6.0% (−19.6% to +7.5%) | −9.2% to +8.6% |
| H4 job ads | −7.3% | −7.1% (−14.9% to +0.7%) | +0.5% | −27.3% (−52.1% to −2.5%) | −20.6% to +6.4% |
| H5 hours per worker | +0.7% | −0.1% (−1.2% to +1.0%) | −0.9% | +1.0% (−2.3% to +4.3%) | −2.1% to +2.0% |

What this means:

- **Most of the H1 employment gap opened before ChatGPT.** More exposed occupations were about 4% above their own trend in 2014–2019 relative to the year before the break, and almost level with it afterwards (−0.3%). The pooled −3.7% therefore mostly reflects a shift between 2019 and 2022, during and after COVID, not a change since generative AI. This explains why the H6 placebo could not be passed, and it is the main reason H1 to H5 are not treated as credible.
- **Job ads are the only outcome with a post-2022 gap.** The event-study average (−7.1%) is close to the pooled estimate, so the ads gap is not a pre-2022 shift. But its interval includes zero, it is inside the placebo spread from the back-test (section 11), and it includes zero at every M.
- **The top-band job-ads contrast (−27.3%) is exploratory.** It is one of twelve band contrasts, it was not fixed in advance, the bands do not fall steadily (band 2 is −15.9%, bands 3 and 4 about −5%), and it is not tested against the placebo spread. It is published as a lead for the next fixed test, not a finding.
- **The band patterns differ by outcome.** For employment the gap deepens from band 2 to band 4 (−3.6%, −4.3%, −6.5%) and levels off in band 5 (−6.0%), but every band's interval includes zero and the pre-2022 shift above applies to all of them. Job ads show no steady pattern, and hours none at all. The single-slope estimates in section 10 are averages over these patterns.
- No breakdown value is reported, because no usual interval excludes zero.

**What is planned, not yet run:** synthetic difference-in-differences as a standard robustness check (as in Kauhanen and Rouvinen 2025 for Finland); a peer-reviewed second exposure index (Felten, Raj and Seamans 2021, or Eloundou et al. 2024) mapped to ANZSCO, alongside ILO 2025; and the full Rambachan and Roth estimator. The next test plan (OSCA data after February 2026) will be filed on a public registry before it is run.

## 13. Amendment 3, after an outside methodology review (21 December 2026)

An outside review of the method, read critically rather than adopted whole, raised points about what the tests can detect, the break date, and whether the site's figures agree. This amendment records what was checked and added. It is a dated deviation, not a silent edit: the hypotheses, the verdict rules and every verdict in section 10 stand, and all stay Inconclusive. The only change to section 10 is wording: the H3 automation row said "Supported on its own", which read as a finding; it now says the nominal interval excludes zero but the result does not survive the Holm correction (adjusted p = 0.13).

Run with `python -I analysis/amendment3.py --out analysis/results/amendment3-v1.json` (999 draws, seed 20261220); results in [`analysis/results/amendment3-v1.json`](../analysis/results/amendment3-v1.json).

**1. Reproduction.** H1, H4 and H5 were re-run from the repository's code and data. Estimates and 95% intervals match section 10 exactly.

**2. Break timing.** EQ08 maps each quarter to its mid-quarter month, so 2022 Q4, the first "post" quarter, is the November 2022 survey, collected before ChatGPT's public release on 30 November 2022 (job ads for 2022 Q4 average October to December). A sensitivity run starts the break at 2023 Q1, the first quarter wholly after release. Section 4's break stays the main specification.

| Test | Break 2022 Q4 (fixed) | Break 2023 Q1 (sensitivity) |
| --- | --- | --- |
| H1 employment | −3.7% (−8.4% to +1.0%) | −3.8% (−8.3% to +0.8%) |
| H4 job ads | −7.3% (−19.0% to +4.3%) | −7.3% (−18.8% to +4.2%) |
| H5 hours per worker | +0.7% (−0.5% to +1.8%) | +0.7% (−0.4% to +1.8%) |

The break date does not drive any result.

**3. What the tests can detect.** The minimum detectable effect (80% power, 5% two-sided) is 2.8 times each estimate's cluster-robust standard error:

| Test | Standard error | Minimum detectable effect | Smallest effect worth detecting |
| --- | --- | --- | --- |
| H1 employment, unit groups | 2.3 points | 6.5% per SD | 1% |
| H1 employment, sub-major groups | 2.0 points | 5.7% per SD | 1% |
| H2 young minus 35+ | 5.3 points | 14.9% per SD | 2% |
| H3 automation (both doses) | 3.0 points | 8.3% per SD | 1% |
| H4 job ads | 5.2 points | 14.6% per SD | 1% |
| H5 hours per worker | 0.6 points | 1.7% per SD | 0.5% |

This matches section 7's simulations and states their consequence directly: with this data an effect would have to be several times the smallest effect worth detecting before the tests could reliably find it. Inconclusive results are therefore expected while effects are small, and are not evidence of no effect.

**4. The H6 gate cannot be passed at this noise.** Section 5 makes H1 to H5 credible only if H6 is Rejected, which needs H6's 90% interval inside ±1%. The fake-break interval is ±2.8% wide (±6.0% for the low-exposure group), so H6 could not have come out Rejected even with an estimate of exactly zero. The gate stays as fixed. What it means is stated plainly: "not credible" follows from the noise, not only from a pre-AI "effect". The event-study comparison in section 12 (most of the H1 gap opened before ChatGPT) is the more informative read of credibility, and the public findings now lead with it, with the fixed pooled estimate beside it.

**5. One job-ads figure, not two.** The Overview and the Research page computed the job-ad change for "the most and least exposed fifth" in two ways (equal numbers of occupations with summed ads, against fifths of 2022 ad volume with averaged log changes), giving 37.6% against 20.6% on one and 42.7% against 27.5% on the other. Both now use one definition: fifths that each hold a fifth of 2021 employment, the weights of section 2, from one function (`AIWW_Trends::fifths()`), and the Research sentence quotes the Overview's own figures. The descriptive exposure gradient is also weighted by 2021 employment rather than base-period size. These are descriptive figures, not tests, so no verdict is affected.

**6. Public wording.** While no formal test is Supported, the headline says there is no clear AI effect, whatever the descriptive intervals show; the unweighted descriptive run no longer shapes it. Job-ad figures are shown with the post-COVID boom (job ads peaked in 2022) and the fake-date spread from section 11. A label that called February 2022 the month ChatGPT launched is corrected.

**Not adopted from the review.** A formal governance structure, a full scoping review, a 25-item issue tracker, a labelled test set for the AI model panel and the ANZSCO-to-OSCA concordance work were judged out of proportion for a one-person project whose main employment series ended in February 2026. They are recorded here as considered and deferred.


## 14. H8: does the exposure gap widen as AI capability grows? (fixed 21 December 2026, before it was run)

This section fixes a new test, H8, as a dated amendment. It was written, with its code (`analysis/h8.py`, `analysis/capability.py`) and the capability data (`data/history/metr_horizons.csv`), and committed publicly **before H8 was run on any real outcome data**. The code was checked only on simulated panels and on the real panel with every outcome replaced by random noise. Like c6655ca, this is a public date-stamp in the code history, not a registry filing. H8 is numbered after H7, which is already fixed in section 4 as a descriptive check (the exposure of occupations named in counted events, not run until there are 30 counted events). H7 had been left out of `data/hypotheses.json` because it has no verdict; it was added there on 22 December 2026, unchanged from section 4, so the public list runs H1 to H8. H8 is a **secondary test**: it sits outside the H1 to H5 Holm family, never changes a verdict in sections 10, 12 or 13, and does not change the site's headline.

**Disclosure.** The plan is not blind to the outcome data. Sections 10, 12 and 13 already publish pooled, banded and event-study estimates for employment and job ads on the same data, including that most of the employment gap opened before ChatGPT and that job ads carry a post-2022 gap inside the placebo spread. What is fixed here, before running, is the capability measure, the model, the checks and the verdict rules.

### 14.1 Why

Model 1 switches AI on in one step at 2022 Q4 and gives every occupation a fixed exposure score. But AI capability has kept compounding since, and the literature review (Casas et al. 2026) finds exposure rising in every occupation. If AI is changing work, the gap between more and less exposed occupations should widen as capability grows, not just shift once. H8 tests that.

*Note added 23 December 2026, after the test: Casas and others (2026) could not be read in full and is no longer relied on. The plan is left as written. H8's result was inconclusive and no finding depends on the citation.*

### 14.2 Capability measure

METR's 50% task-completion time horizon: the length of task, timed by skilled humans, that a model finishes alone half the time (Kwa et al. 2025, arXiv:2503.14499). It was chosen over benchmark averages because it measures autonomous work in hours, the closest published measure to an AI doing a piece of a job, and because METR publishes the raw runs, so every number can be recomputed in code.

- **Source.** METR's raw runs for task suites v1.0 and v1.1, repository `METR/eval-analysis-public`, commit `52cb829`, with SHA-256 hashes in `analysis/capability.py`. The raw files are not stored here (about 40 MB, and the METR repository states no licence; its website says all rights reserved). Only the per-model horizons computed from them are stored, with the source cited.
- **Computation.** METR's method: weighted logistic regression of success on log2 of human task time, diversity weights, regularisation 1e-5. The recomputed horizons are within about 10% of METR's published figures for the same suite (for example o3 120 against 121 minutes, Claude 3.7 Sonnet 60 against 60, GPT-5 203 against 214, Claude Opus 4.5 293 against 320), and well inside METR's own confidence intervals.
- **Frontier.** The longest horizon among models publicly released before the first day of each quarter (a running maximum). The v1.1 suite is used for every model it measures; GPT-2, GPT-3 and GPT-3.5 come from v1.0, rescaled by the median ratio over the 16 models on both suites (METR's own stitching).
- **Dose.** `R_t` = doublings of the frontier since the start of 2022 Q4 (zero before). It rises from 0 to 9.4 doublings by 2026 Q1: flat at 2.9 from 2023 Q2 to 2024 Q2, then steep.

### 14.3 Model

```
y~_ot = alpha_o + gamma_(major group, quarter) + beta_s * E_o * Post_t + beta_c * E_o * R_t + u_ot
```

Everything except the `beta_c` term is Model 1 exactly (section 4): unit groups, detrending on 2014–2019 with the cycle term, COVID quarters dropped, 2021 employment weights, clustering by occupation, wild cluster bootstrap with 999 draws and seed 20261220. The step term stays in so that a one-off shift at the break, including the 2019 to 2022 shift found in section 12, cannot be read as a capability effect: `beta_c` is identified only by how the gap moves within the post-break years.

**Sample end: 2026 Q1** for both outcomes, the last quarter whose frontier rests only on measured models (the public METR data ends with models released in February 2026).

| Test | Outcome | Direction | Smallest effect worth detecting |
|---|---|---|---|
| H8a | log job ads (JSA IVI), unit groups | `beta_c` below zero | 0.25% per SD per doubling |
| H8b | log employment (ABS EQ08), unit groups | `beta_c` below zero | 0.25% per SD per doubling |

The SESOI is 1% per SD for every four doublings. The post-break mean of `R_t` is 4.5 doublings, so it matches the 1% SESOI of H1 and H4 over the period. H8a and H8b are Holm-corrected as a pair.

### 14.4 Separating capability from a steady post-2022 trend

The main weakness, raised in the outside review: with 14 post-break quarters of one national series, any gap that simply widens year by year will also load on a rising capability series. Across the post-break quarters `R_t` and years since the break correlate at 0.97. So the plan adds a fixed **horse race** (S2): the same model with a third term, `E_o` times years since the break. The only thing that separates the two is the shape of the capability path (flat mid-2023 to mid-2024, then steep).

Simulated before running (`python -I analysis/h8.py power`; the horse race by the same functions; 40 to 100 runs per cell, 199 draws, real exposure scores):

| True pattern | Noise (SD) | Main `beta_c` 95% interval excludes zero | Horse-race `beta_c` excludes zero | Horse-race time term excludes zero |
|---|---|---|---|---|
| Capability, −0.5% per doubling | 0.05 | 100% | 90% | 0% |
| Capability, −0.5% per doubling | 0.11 | 100% | 33% | 0% |
| Capability, −1% per doubling | 0.11 | 100% | 85% | 0% |
| Steady trend, −1% per SD per year | 0.11 | 83% | 2.5% | 13% |
| Steady trend, −2% per SD per year | 0.11 | 100% | 2.5% | 35% |

So the main term alone cannot tell capability from a steady trend: it picks up a steady trend 83 to 100% of the time. The horse race almost never credits a steady trend to capability (2.5%), but it finds a real capability effect only when the effect is large. The verdict rule therefore needs both:

- **Supported (linked to capability):** the main `beta_c` meets the section 5 rule (95% interval below zero and estimate at or beyond −0.25%), **and** the horse-race `beta_c` interval also excludes zero below zero, **and** for job ads the main `beta_c` lies outside the placebo spread (14.5).
- **Widening, not attributable to capability:** the main term meets the section 5 rule but the horse race does not. Reported as a gap that widens after 2022, which this data cannot tie to capability rather than to time.
- **Rejected:** the main `beta_c` 90% interval lies inside ±0.25%.
- **Inconclusive:** anything else.

**Power, stated plainly.** In simulation the main term reaches the SESOI about 45% of the time at the SESOI and about 90 to 97% at twice it. Those simulations assume clean occupation trends. On the real data, the minimum detectable effect for the existing tests is several times their SESOI (section 13, item 3), and the placebo spread for job ads is −13% to +11%. Real power for H8 is therefore lower than the simulations show, and the minimum detectable effect will be published from the real standard error beside the result, as in section 13. Inconclusive is the expected result.

### 14.5 Checks, fixed now (reported, never used to change the verdict except as stated in 14.4)

1. **Placebo spread for job ads (section 11, rule 1).** The real capability path from 2022 Q4 is placed at the five pre-AI fake breaks of `analysis/backtest.py` (2012 Q4 to 2016 Q4, three years after each). Employment uses the four fake breaks from 2017 Q4 to 2019 Q2 (the H6 design), reported only.
2. **Shuffle test (section 11, rule 2).** Exposure permuted within major group, 500 shuffles, seed 20261221; one-sided and two-sided p-values for `beta_c`.
3. **Two-year minimum (section 11, rule 3).** Met: 14 post-break quarters.
4. **Ramp only.** `beta_c` without the step term.
5. **Lags.** Capability 1, 2, 3 and 4 quarters earlier, since hiring may respond with a delay. Reported as a sensitivity; the verdict uses lag 0 only, so that no lag can be picked after the fact.
6. **Second series.** The v1.0-only METR frontier.
7. **Longer job-ads window.** Job ads to 2026 Q4 with the frontier held at its last measured value; a lower bound on capability after early 2026.
8. **A second capability index, when available.** The Epoch Capabilities Index (CC BY) frontier, per 10 points since 2022 Q4, will be added as a check once its data can be downloaded here. A capability link is described as robust only where both series agree in sign and significance.

### 14.6 Limits

- METR's tasks are mostly software, research and reasoning tasks. A national frontier measure is a proxy for what AI can do in a given occupation, not a measure of Australian adoption.
- `R_t` is one national series, the same for every occupation. H8 cannot separate capability from any other force that grew over the same quarters in a similar shape and hit exposed occupations harder (for example interest rates or offshoring). The horse race only rules out a straight-line trend.
- The capability series ends with models released in February 2026; occupation employment by unit group ends in February 2026 (section 2).
- Model release is not use: firms adopt with a delay that the lag check only partly covers.

### 14.7 How the ECI check is built (deviation recorded 21 December 2026, before the ECI check was run)

Item 8 of 14.5 fixed the ECI ramp as points "since 2022 Q4". Epoch's model file (`https://epoch.ai/data/eci_scores.csv`, CC BY, downloaded 21 December 2026, stored as `data/history/epoch_eci.csv`) has no model released before February 2023, so ECI has no value at 2022 Q4. The ECI ramp is therefore counted from the start of 2023 Q2, the first quarter with an ECI frontier (GPT-4, March 2023): ECI frontier points above that value, per 10 points, zero before. This leaves the GPT-3.5 to GPT-4 jump out of the ECI ramp (the step term still covers the break), so the ECI check measures only capability growth after GPT-4. Everything else is as 14.3 and 14.4. Because ECI is measured to December 2026, the check is also run on job ads to 2026 Q4 without holding the frontier. This construction was committed before the ECI check was run; the METR results had already been computed when it was written.

### 14.8 Results (run 21 December 2026)

Run with `python -I analysis/h8.py run` and `python -I analysis/h8.py eci` on the plan as committed in `fa3d2b1` and `bcd7045`, 999 draws, seed 20261220; every estimate is in [`analysis/results/h8-v1.json`](../analysis/results/h8-v1.json). Effects are per SD of automation exposure per doubling of the frontier METR time horizon, which went from about 30 seconds (GPT-3.5) at the start of 2022 Q4 to about 6 hours (GPT-5.2) at the start of 2026 Q1: 9.4 doublings.

| Test | Capability term `beta_c` | 95% interval | With a time trend beside it (S2) | Step term | Minimum detectable `beta_c` | Verdict |
|---|---|---|---|---|---|---|
| H8a job ads | +0.06% | −0.84% to +0.96% | −0.14% (−0.79% to +0.52%) | −7.8% (−17.2% to +1.7%) | 1.2% | Inconclusive |
| H8b employment | −0.26% | −0.92% to +0.40% | −0.22% (−1.29% to +0.85%) | −2.5% (−8.5% to +3.5%) | 0.9% | Inconclusive |

Holm-adjusted p-values: H8a 0.91, H8b 0.87. Neither is Rejected: neither 90% interval lies inside ±0.25%.

Checks (section 14.5):

- **Placebo spread.** With the real capability path placed at pre-AI fake breaks, job ads gave −1.6% to +1.3% per doubling and employment −1.2% to +0.8%. Both real estimates sit well inside.
- **Shuffle test.** One-sided p 0.53 (job ads) and 0.20 (employment).
- **Ramp without the step term.** Job ads −1.0% (−2.8% to +0.7%); employment −0.6% (−1.3% to +0.1%). Without the step term, the ramp absorbs the one-off gap at the break, which is why the step stays in the main model.
- **Lags of 1 to 4 quarters.** Job ads +0.0% to +0.3%; employment −0.2% to −0.3%. No lag changes the picture.
- **METR v1.0-only series.** Job ads −0.0%, employment −0.3%.
- **Job ads to 2026 Q4, frontier held.** +0.1% (−0.8% to +1.0%).
- **Epoch Capabilities Index (14.7), per 10 points since GPT-4.** Employment −0.7% (−2.2% to +0.8%); job ads +0.6% (−1.4% to +2.6%); job ads to 2026 Q4 +0.4% (−1.3% to +2.1%). With a time trend beside it, the job-ads ECI term turns positive and its interval excludes zero (+4.2%, +1.8% to +6.6%): the opposite of the hypothesis, and with two near-collinear ramps it is read as an artefact, not a finding.

What this means:

- **The job-ads gap did not widen as capability grew.** Exposed occupations' ads sit about 8% per SD below their path after the break (not significant, as in H4), but that gap appeared in one step and has not grown with the nine doublings of capability since. Across 9.4 doublings, the upper end of the interval allows at most about 0.8% per doubling, so a gap widening by much more than 8% per SD in step with capability is unlikely. The same holds on the ECI and on job ads to 2026 Q4.
- **Employment points the expected way but cannot be distinguished from zero.** The estimate is −0.26% per doubling, right at the smallest effect worth detecting, with an interval from −0.9% to +0.4%. The time-trend check and ECI give the same sign. This is worth watching as data after February 2026 arrive, but it is not a finding.
- **Capability has outrun measurable labour-market change.** The capability frontier grew about 650-fold over the period; neither outcome tracks it. That fits the literature (Anthropic 2026, no rise in unemployment for exposed US workers) and the view that adoption, not capability, is the binding step. It does not show that capability will not matter: H8 cannot see effects smaller than about 1% per doubling, and it measures only what happened to February 2026 (employment) and November 2026 (job ads).
- **Limits (14.6) apply in full.** One national capability series cannot be separated from other forces that grew in the same shape.

## 15. Amendment 4: the literature review's remaining checks, and a test of leading indicators (fixed 23 December 2026, before it was run)

The principal researcher asked on 23 December 2026 for the literature review's recommendations to be built in, and for the research to look forward as well as back. This section fixes three checks. It was written, with its code (`analysis/amendment4.py`), and committed publicly **before any of them was run on real outcome data**. The code was checked only on simulated panels (`python -I analysis/amendment4.py selftest`).

**Disclosure.** The plan is not blind. Sections 10 to 14 already publish results on the same outcome data. No verdict in those sections can change because of this one.

### 15.1 Synthetic difference-in-differences (a robustness check, no verdict)

- **Method.** Arkhangelsky, Athey, Hirshberg, Imbens and Wager (2021, *American Economic Review*). It picks weights on comparison occupations and on earlier quarters so that the comparison group tracks the exposed group before the break.
- **Groups.** Occupations in the most exposed fifth of 2021 employment (band 5 of section 12) against those in the least exposed fifth (band 1). Kauhanen and Rouvinen used tenths in Finland; fifths are used here because Australian unit groups are fewer and noisier.
- **Outcomes.** Log employment, log job ads and log hours per worker, not detrended. Break at 2022 Q4, COVID quarters dropped, only occupations with a value in every quarter kept. Occupations count equally, so this is not an employment-weighted figure.
- **Intervals.** Occupations resampled 500 times, seed 20261223, normal 95% interval.
- **Checks.** A fake break at 2018 Q4 for employment, and the five pre-AI fake breaks of section 11 for job ads. The job-ads estimate is read against that spread.
- **Reading.** Reported beside H1, H4 and H5 as agreeing or not in sign and in whether the interval excludes zero.

### 15.2 A second, peer-reviewed exposure index

- **Index.** Tolan, Pesole, Martínez-Plumed, Fernández-Macías, Hernández-Orallo and Gómez (2021, *Journal of Artificial Intelligence Research*, 71), Table 8: an exposure percentile for 119 ISCO-08 minor groups. **This is a change from section 12**, which planned Felten and others (2021) or Eloundou and others (2024). Neither published version could be obtained in full, and the project now relies only on papers it can read in full.
- **Mapping.** ANZSCO 2022 to ISCO-08 with the ABS correspondence (Table 4). A unit group's score is the mean over its 6-digit occupations of the mean score of their linked ISCO minor groups. Fourteen of 357 unit groups have no score (mainly farm and forestry labourers, crop and mixed farmers, and defence).
- **What it is not.** It measures research effort in all AI from 2008 to 2018, before generative AI, and it is a rank rather than an amount. It makes no claim about automation or replacement. It is a check on whether results depend on one organisation's scores, not a better measure.
- **Tests.** H1, H4 and H5 with Model 1 unchanged, and the event-study average of section 12. JSA automation exposure is run again on the same 343 occupations, so any difference comes from the index and not the sample. Reported: the rank correlation of the two indices, and whether sign and verdict agree. It changes no verdict.

### 15.3 L1: do job ads lead employment?

Official employment figures by occupation arrive late, so the research needs measures that move first. Job ads are commonly called a leading indicator, but that is usually shown for the whole economy. H4 assumed it for occupations and never tested the lead, because its first step was Inconclusive. L1 tests it directly.

- **Model.** For each occupation and quarter: the change in log employment over the next *h* quarters, on the change in log job ads over the past year, holding fixed the change in employment over the past year. Major-group by quarter fixed effects, so whole-economy and broad-sector swings are removed. 2021 employment weights, errors clustered by occupation, wild cluster bootstrap with 999 draws, seed 20261220. No window may touch a COVID quarter.
- **Main test.** *h* = 4 quarters. Horizons 1 to 3 are reported beside it.
- **Smallest effect worth detecting.** 0.05: job ads 10% lower go with employment about 0.5% lower a year later.
- **Verdict.** Section 5's rules, direction positive. **Supported** means job ads may be called a leading indicator for occupations in this project. **Rejected** or **Inconclusive** means they may be called only a candidate.
- **Checks.** The same model before and after COVID separately; the reverse (does employment lead job ads?); and an out-of-sample test that fits the model on windows ending before COVID, then predicts changes after it with and without job ads. A leading indicator should reduce the error.
- **Limits, stated now.** L1 is about job ads and employment in general, not AI. Leading is not causing. Unit-group employment comes from a sample survey and is noisy, which makes a lead harder to find. The after-COVID part covers a short period.

### 15.4 A measure of AI use (plan only, nothing run)

Exposure is not use. The preferred measure is the share of an occupation's Australian job ads that ask for AI skills, following Mason, Chen and Evans (2025). It will be run only when all of these hold, and a dated section fixing the model has been committed first:

1. A series by occupation, or by industry with a published mapping, covering at least two years, whose licence allows the results to be published.
2. A fixed list of AI terms, published with the plan. "AI" also appears in ads as wording, so the terms must name skills or tools.
3. The measure is dated **before** the outcome it is compared with, so that use in one period is set against jobs in a later one.
4. It enters beside exposure, not in place of it, and firms' or occupations' past ads are held fixed.

The ABS now asks businesses in its quarterly Job Vacancies Survey whether AI has changed their vacancies. That is a measure of reported effect by industry, not of use, and will be tracked as described in METHODOLOGY.md section 8.

### 15.5 Results (run 23 December 2026)

Run with `python -I analysis/amendment4.py run` on the plan and code committed in `228d658`. One line was changed before any result was seen: the rank correlation needed a library that is not installed, so it is now computed from ranks directly. Every estimate is in [`analysis/results/amendment4-v1.json`](../analysis/results/amendment4-v1.json). **No verdict in sections 10 to 14 changes.** Log changes are shown as percentages in the same way as the earlier sections, except where noted.

**Synthetic difference-in-differences: most against least exposed fifth**

| Outcome | Estimate | 95% interval | Against H1, H4 or H5 |
| --- | --- | --- | --- |
| Employment | +2.4% | −6.2% to +11.0% | Opposite sign; both intervals include zero |
| Job ads | −25.0 log points (about −22%) | −34.3 to −15.6 log points | Same sign; **this interval excludes zero, H4's does not** |
| Hours per worker | +1.1% | −1.0% to +3.1% | Same sign; both intervals include zero |

- The fake break at 2018 Q4 finds nothing for employment (−0.5%, −6.0% to +4.9%).
- The five pre-AI fake breaks for job ads give −11.2 to +2.8 log points, so the real estimate lies outside them. Five is a small number to compare with, and each covers three years after the break against four for the real one.
- Finland's published study found no significant employment difference with the same kind of method. The Australian employment result agrees.

**Second exposure index** (343 occupations; 338 for job ads)

The Tolan index ranks occupations only partly like JSA's: the rank correlation is 0.50 with automation and 0.70 with augmentation.

| Outcome, per SD | JSA automation, same occupations | Tolan index | Tolan, against the year before the break |
| --- | --- | --- | --- |
| Employment | −3.9% (−8.7% to +0.9%) | +3.8% (0.0% to +7.5%) | +1.0% (−2.7% to +4.8%) |
| Job ads | −7.6% (−18.6% to +3.4%) | −17.9% (−26.4% to −9.4%) | +2.0% (−4.7% to +8.8%) |
| Hours per worker | +0.7% (−0.4% to +1.9%) | −0.1% (−1.2% to +1.0%) | +0.1% (−1.0% to +1.1%) |

- **Employment changes sign with the index.** The H1 estimate depends on whose exposure scores are used, so it should not be read as leaning towards an AI effect.
- **Job ads fall on both, but not at the same time.** On the Tolan index the pooled gap would meet section 5's rule for Supported. Its event study shows the gap was already there in the year before ChatGPT: the change since then is +2.0%, not clearly different from zero.

**L1: do job ads lead employment?** Verdict: **Inconclusive**. Job ads stay a candidate leading indicator.

| Quarters ahead | Employment change for each 1.00 log change in job ads over the past year | 95% interval |
| --- | --- | --- |
| 1 | 0.010 | −0.004 to 0.022 |
| 2 | 0.014 | −0.006 to 0.035 |
| 3 | 0.023 | 0.000 to 0.046 |
| **4 (main)** | **0.043** | **0.019 to 0.066** |

- Job ads do move first. The four-quarter interval excludes zero, and the reverse does not hold: past employment does not predict job ads (0.007, −0.016 to 0.030).
- The lead is small, just under the 0.05 fixed as worth detecting. An occupation whose ads fell about 10% had employment about 0.4% lower a year later than similar occupations.
- It is similar before COVID (0.049, 0.017 to 0.081) and weaker and unclear after it (0.031, −0.012 to 0.074).
- **It did not improve prediction.** Adding job ads left the error of forecasts after COVID unchanged (ratio 0.9996 over 3,141 occupation-quarters). Noise in occupation-level employment swamps a lead this small.

### 15.6 Follow-up not in the plan: when did the job-ads gap open?

The synthetic result for job ads was larger than expected, so its yearly path was looked at **after** the estimate was seen. This is exploratory.

Measured from the method's own weighted earlier quarters, the gap between the most and least exposed fifths was about +15 log points in 2019, −11 in early 2022, −17 in 2023, −22 in 2024, −30 in 2025 and −36 in 2026. So:

- About 25 points of the move happened between 2019 and early 2022, **before** ChatGPT.
- The gap has kept widening in every year since. That is a clearer pattern than H4 showed, and different from H8, which compares occupations within broad groups and finds no widening.
- A gap that was already widening quickly breaks the assumption behind the method. The estimate cannot separate AI from whatever began earlier. A post-COVID rise in ads for in-person jobs is one possibility, not tested here.
- The comparison is across broad groups (for example office work against manual work), while Model 1 compares occupations within them. That may explain much of the difference from H4.

**What this means.** The job-ads gap is the strongest signal in the project and the one to watch. It is not yet evidence of an AI effect. The next fixed test should ask whether it holds within broad groups, and against a comparison that was not already pulling away.

## 16. Note on dates (24 December 2026)

Every mention of ChatGPT in this document means its public release on **30 November 2022** ([OpenAI's announcement](https://openai.com/index/chatgpt/)). Sections 1 and 13 already say so. Other sections say only "before ChatGPT" or "since ChatGPT", and are left as written because this is the dated record of the plan. The break in the models stays at 2022 Q4, with 2023 Q1 as the sensitivity check in section 13. No hypothesis, rule, test or result changes.

## 17. Media-attention check: does news about AI make reports link job cuts to AI? (fixed 24 December 2026, before any news counts were collected)

The principal researcher approved these rules on 24 December 2026, before any news counts were collected and before the search in 17.3 was run. Any later change is dated here and reported as a deviation.

> **On hold (note added 24 December 2026).** The principal researcher has put this check off until later. No past rounds and no news counts have been collected.
>
> The search in 17.3 cannot be run as written. ABC News, SmartCompany and Mediaweek ask AI crawlers to stay out, Information Age blocked our request, and Guardian Australia's search service needs a key that has not been set up. Only iTnews could be searched. A trial read its headlines from January 2023 and found about 17 that appear to report Australian job cuts. None was checked or coded.
>
> The search source will be changed by a dated note here before anything is collected. The estimate of 70 to 120 past rounds in 17.4 came from an ordinary web search, so it may not hold for another source. The other rules stand.

### 17.1 What it is for

When AI is in the headlines, reporters, unions and others may be quicker to raise it in stories about job cuts. If so, some weaker AI links in this tracker reflect the news of the day. This is a check on a possible bias. **It never changes the counter, a grade, a hypothesis test or a verdict, and it is not a leading indicator.**

**Question.** In months when AI takes up more of the news than usual for that year, is AI raised more often in reports of Australian job cuts?

### 17.2 What had been seen before this was written

The plan is not blind to the job-cut records. On 24 December 2026 the feed held 113 rounds. In 11 the employer gave AI as a reason. In 27 of the other 102, someone other than the employer raised AI. These patterns had also been looked at:

- AI was raised, other than as the employer's stated reason, in 11 of 18 rounds sourced to Information Age and 4 of 36 sourced to ABC News.
- AI was raised in any way in 10 of 30 rounds announced since 24 September 2026, and in 6 of 13 in the three months before.

A small trial search on 24 December 2026 looked at how many past rounds could be found (17.4). It read headlines, search results and lists. Some of those headlines mention AI. No AI link was coded.

### 17.3 Rounds

- **Period.** Rounds announced from 1 January 2023. Earlier rounds are left out because ChatGPT was released on 30 November 2022. A comparison across that date would mix two things: more news about AI, and AI tools becoming available.
- **Search that ignores AI.** For each month, the same searches are run on the same outlets, using only words for job cuts: "job cuts", "redundancies", "jobs to go", "retrenched", and "closure" with "jobs". No search may include AI, automation, technology or a product name. Outlets: ABC News, Guardian Australia, Information Age, iTnews, SmartCompany and Mediaweek. Every round that meets CODEBOOK.md section 2a goes in, whether or not AI is mentioned.
- **The same search covers every month**, including 2025 and 2026, which are already logged. The main result uses only rounds that this search finds. Rounds logged by other routes are added in a repeat analysis. Without this, older and newer rounds would have been found in different ways.
- **Kept apart.** Past rounds go in their own file. They do not enter the counter through this check. If one has an employer-stated AI link, it goes to the normal review.
- **How complete it is.** The rounds found for 2023 and 2024 are compared with a list made by someone else (WorkforceSignal had 15 for those years on 24 December 2026), and the share found is published. Rounds per month are published too.

### 17.4 How many rounds, and when

The trial search looked at March 2023 and August 2024. From results and lists only, it suggested about three to five usable rounds a month. For 2023 and 2024 that would be **about 70 to 120 rounds**. This is a rough estimate from two months, and no round was checked against the codebook.

**The test is run once, when 220 rounds are ready**, not counting those where the employer itself gave AI as a reason. It is not run earlier, and it is not repeated to get a clearer answer. If 220 have not been reached by 31 December 2028, it is run on what there is.

| Rounds | Chance of detecting a 15-point rise | Chance of detecting a 20-point rise |
|---|---|---|
| 102 (logged now) | 35% | 52% |
| 172 (70 past rounds added) | 55% | 81% |
| 222 (120 past rounds added) | 71% | 91% |
| 322 (120 past rounds, and 100 new ones over two years) | 80% | 97% |

A 15-point rise means, for example, from 20% of rounds to 35%. These figures come from made-up data (`analysis/attention_power.py`), with a false alarm in about 4% to 5% of runs. The rates assumed for 2023 and 2024 are guesses. **So 220 rounds can show a large effect but could miss a moderate one.** Waiting for about 320 would add little for the extra time.

### 17.5 Measures

- **News attention.** The share of all stories, not the number, that mention "artificial intelligence" or "AI" as a word, in the 28 days before the announcement. The announcement day is left out. Stories about job cuts are left out of both sides of the share, so the cuts cannot create the attention.
- **Source.** Guardian Australia, through its article search service, which returns articles by date. It has not been tried from here. If it cannot give these counts, the source is chosen again, and the change is dated here, before any count is compared with a round. One outlet is a narrow measure, so the result is repeated with ABC News if its stories can be counted in the same way.
- **High or low.** A round is "high attention" if its 28-day share is above the middle value for rounds announced in the same calendar year. Comparing within a year keeps the steady growth of AI, and of AI news, from being read as an effect of news.
- **Outcome.** Yes if someone other than the employer raised AI (grade reported, possible or disputed, with `linked_by` other than `employer_general`). Otherwise no. Rounds where the employer gave AI as a reason are left out of the main result, because the coding does not record whether others raised it too.

### 17.6 Guardrails on the coding

- All AI links are coded, and the coding saved in a dated commit, **before** any news count is collected.
- **Unlikely cause.** Some cuts are unlikely to have been caused by AI: shop, plant and mine closures, the end of a contract, and insolvency. They are marked from the employer, date and stated reasons only, **without seeing the AI link**.
- AI does the first coding. The principal researcher checks a random 40 rounds against the sources, and the share they agree with is published.
- Unknown stays unknown. A round without a clear announcement date is left out and counted.

### 17.7 Calculation

An ordinary regression (linear probability model) on rounds:

`AI raised (0 or 1) = high attention (0 or 1) + outlet group + size of cut + calendar year`

- Outlet group: ABC News, specialist press, all others. Size: unknown, under 100, 100 to 499, 500 or more Australian jobs.
- The figure for high attention is the answer: the difference in percentage points. Its margin of error is clustered by month, because rounds in the same month share the same news. The range is the estimate plus or minus 2.2 standard errors. That is wider than the usual 2.0, which gave too many false alarms in trials.

### 17.8 How the result is read (fixed in advance)

| Reading | Rule |
|---|---|
| News attention appears to matter | The whole range is above zero, and the estimate stays above zero when each outlet group is left out in turn |
| No large effect | The whole range is below 15 points |
| Cannot tell | Anything else |

If the first two both apply, both are reported.

Reported beside it, as description only:

- the same result for the "unlikely cause" rounds. A rise there points more clearly to news attention, because AI is an unlikely reason
- the same calculation with the employer's own stated AI reason as the outcome, using all rounds
- the share of stories about AI agents acting on their own, month by month.

Until the test is run, only the number of rounds collected is published.

### 17.9 What it cannot show

- That a report was wrong to raise AI, or that AI did or did not cause any cut.
- An effect of news alone. New AI products create both news and real change, and comparing within a year reduces this problem without removing it.
- Cuts nobody can find now. Small, regional and paywalled stories are harder to find the older they are, and remembered cuts may be the more dramatic ones. If old stories that mention AI are easier to find, AI links in 2023 and 2024 will look too common.

## 18. Redundancy and what follows it, by AI exposure (fixed 2 January 2027, before it was run)

The principal researcher supplied Jobs and Skills Australia's (JSA) *Recent trends for displaced workers in Australia* (September 2026), with its two data spreadsheets, on 2 January 2027 and asked for them to be built in. They give something this project has lacked: **actual redundancies by occupation**, from tax records. This section fixes how they are compared with AI exposure. It was written with its code (`analysis/displaced.py`) and the converted data (`data/history/jsa_displaced_*.csv`), and committed publicly **before redundancy or its outcomes were compared with any exposure score**. The code was checked on simulated outcomes only.

### 18.1 What had been seen before this was written

- The executive summary, introduction and technical appendix of the JSA report, and passages in the rest that mention AI. They say that redundancy moved away from mining, technical and trade jobs **towards professional and managerial jobs, including ICT, media, finance and human resources**, that the national rate was 1.0% in 2015-16 and 0.7% in 2023-24, and that rates rose for ICT managers and finance managers in one industry. Many of those occupations are fairly exposed to AI, so a positive R1 would not be a surprise.
- The national rows of both spreadsheets, and the number of occupations in each table. No occupation's figures were looked at, and none were joined to exposure scores except to check that the codes match.
- Isaac Gross's June 2026 working paper, which finds little sign of AI-related displacement in payroll records to October 2025.

### 18.2 Data

Redundancy means a payment coded "R" in tax records, made by the person's main employer. The code also covers early retirement schemes, invalidity and some compensation. Casual staff, people in the job under a year, and staff of small businesses are mostly missing, because they are usually not owed redundancy pay. Years are financial years, so 2023-24 begins seven months after ChatGPT's release on 30 November 2022. Occupation is the one on the person's tax return for the year before. Counts are rounded.

288 of 357 scored occupations have redundancy rates, for **2015-16 and 2023-24 only**. Between 155 and 220 have outcomes in any one year, for people made redundant in 2015-16 to 2022-23. The rest were not released.

### 18.3 The three tests

All use JSA's automation score, standardised with 2021 employment weights, and compare occupations within the same major group, as Model 1 does.

| Test | Question | Model | Direction | Smallest effect worth detecting |
| --- | --- | --- | --- | --- |
| R1 | Did the redundancy rate change more in exposed occupations between 2015-16 and 2023-24? | Poisson with occupation and major group by year fixed effects, employment as the base; jackknife errors by occupation | Rise | 10% of the rate per SD (0.07 points at the national rate of 0.7%) |
| R2 | Were people from exposed occupations less likely to be back in work a year later? | Percentage re-employed; occupation and major group by year fixed effects, 2021 employment weights, wild cluster bootstrap (999 draws) | Fall | 2 percentage points per SD |
| R3 | Did their earnings a year later change for the worse? | As R2, for the median change in real earnings | Fall | 2 percentage points per SD |

For R2 and R3, the group after the release is people made redundant in **2022-23**, whose outcome falls in 2023-24. The comparison is people made redundant in 2015-16 to 2018-19. Those of 2019-20 and 2020-21 are left out because of COVID, and those of 2021-22 because their outcome year straddles the release. All years appear in the year-by-year figures.

Verdicts follow section 5. The three are Holm-corrected together. They are **secondary tests**: outside the H1 to H5 family, and no result here changes an earlier verdict.

### 18.4 How a result may be read (fixed now)

- **R1 can never show an AI effect, whatever its verdict.** It has one year before the release and one after, eight years apart. Nothing can show whether a gap opened before 30 November 2022. A Supported R1 is reported as "redundancies shifted towards exposed occupations over eight years", with the end of the mining boom named as a likely part of it: 2015-16 was a year of heavy redundancies in mining and trades, which are mostly low-exposure jobs.
- **R2 and R3 count for little if the placebo fails.** The placebo treats 2018-19 as if it came after the release. If its 95% interval excludes zero, the result is published as not credible, whatever its verdict.
- One year of people after the release is less than the two-year minimum in section 11, rule 3. So R2 and R3 are also early readings, even if Supported.

### 18.5 Checks, fixed now (reported, never used to change a verdict)

For R1: no major-group effects; occupations with 30 or more redundancies in both years (JSA's own threshold); office, service and sales groups only (major groups 1, 2, 4, 5 and 6), which removes trades and mining; percentage points in place of relative change; the augmentation score; the second index (Tolan); men and women separately; leaving out each major group in turn; exposure shuffled within major group 500 times; and plain redundancy rates for each fifth of employment by exposure, with no model.

### 18.6 Power (simulated)

`python -I analysis/displaced.py power`, real exposure scores and employment, made-up outcomes. "Noise" is how much an occupation's result varies for reasons of its own: as a share of the rate for R1, in points for R2 and R3.

| Test | Noise | True effect | Interval excludes zero | Supported | Rejected |
| --- | --- | --- | --- | --- | --- |
| R1 | 0.2 | none | 4% | 1% | 83% |
| R1 | 0.2 | 10% | 84% | 52% | 2% |
| R1 | 0.4 | none | 7% | 5% | 4% |
| R1 | 0.4 | 10% | 37% | 37% | 0% |
| R1 | 0.4 | 21% | 77% | 77% | 0% |
| R2, R3 | 4 points | none | 4% | 0% | 70% |
| R2, R3 | 4 points | −2 points | 70% | 52% | 6% |
| R2, R3 | 8 points | −2 points | 26% | 24% | 0% |
| R2, R3 | 8 points | −4 points | 70% | 70% | 0% |

R1 used 100 simulations a row, R2 and R3 used 50. False alarms are close to the intended 5%.

### 18.7 Results (run 2 January 2027, Brisbane time, after the plan was public in commit a7cfef5)

Run once with `python -I analysis/displaced.py run`, 999 draws, seed 20270102. Every figure is in [`analysis/results/displaced-v1.json`](../analysis/results/displaced-v1.json), whose run date is in UTC.

**In plain words.** Redundancies became less common in every fifth of jobs, ranked by exposure, between 2015-16 and 2023-24. They fell least in the jobs most open to AI. We cannot say AI is the reason: the data have one year before ChatGPT's release on 30 November 2022 and one after, and most of the pattern comes from professional jobs. People made redundant from jobs more open to AI did about as well a year later as others at getting back to work. On their earnings, the result is unclear.

| Test | Estimate per SD of exposure | 95% interval | p (Holm) | Smallest effect detectable (80%) | Verdict |
| --- | --- | --- | --- | --- | --- |
| R1, redundancy rate | +15% | +4% to +28% | 0.007 (0.020) | 16% | **Supported** (an association only, section 18.4) |
| R2, back in work after a year | +0.0 points | −1.2 to +1.2 | 0.98 (1.00) | 1.7 points | **Rejected**: a fall of 2 points or more is ruled out |
| R3, change in real earnings after a year | +0.7 points | −1.9 to +3.2 | 0.59 (1.00) | 3.3 points | **Inconclusive** |

Both placebos pass: R2 +0.9 points (−0.3 to 2.1), R3 −0.9 points (−2.4 to 0.7).

**R1 by fifths of employment** (redundancies per 100 employed, no model):

| Exposure to AI | 2015-16 | 2023-24 |
| --- | --- | --- |
| Least exposed fifth | 1.1 | 0.5 |
| Second | 0.8 | 0.5 |
| Third | 1.3 | 0.9 |
| Fourth | 0.8 | 0.7 |
| Most exposed fifth | 1.3 | 1.2 |

**Checks on R1.** It is not a robust result:

| Check | Estimate | 95% interval |
| --- | --- | --- |
| No major-group effects | +19% | +8% to +29% |
| 30 or more redundancies in both years | +16% | +4% to +29% |
| Office, service and sales groups only | +17% | +3% to +33% |
| Men | +23% | +8% to +40% |
| Women | +4% | −5% to +13% |
| Percentage points instead of relative change | +0.11 points | −0.01 to +0.23, includes zero |
| Augmentation score | +7% | −7% to +24%, includes zero |
| Second index (Tolan) | −4% | −15% to +8%, opposite sign |
| Exposure shuffled 500 times | p = 0.02 | |
| Leaving out professionals | +1% | see below |
| Leaving out any other major group | +16% to +21% | |

**What R1 may be read as.** As fixed in section 18.4: redundancies shifted towards exposed occupations over eight years. The end of the mining boom is a likely part of it. It is not the whole of it, because the office, service and sales check still shows the shift, but that check also rests on professionals. The estimate is close to the smallest effect the test can detect, so its size is probably overstated.

**Exploratory, chosen after seeing these results** (`displaced.py posthoc`, [`displaced-posthoc-v1.json`](../analysis/results/displaced-posthoc-v1.json)). Among professionals alone the estimate is +49% (+27% to +75%). Without them it is +1% (−8% to +12%). Two things happened among professionals: redundancy rates fell for engineers and geologists, who have lower exposure and are tied to mining and construction, and rose in several ICT occupations, which have higher exposure. Leaving out engineers and geologists gives +8% (−2% to +19%); leaving out ICT gives +11% (+1% to +21%); leaving out both gives +5% (−4% to +14%). This describes where the shift sits. It does not test why.

**Checked against the source.** JSA itself calls 2015 to 2025 largely a period before AI and says displacement due to AI cannot be identified in these data. Nothing here contradicts that. No earlier verdict changes.

**Deviations.** None from section 18.3 to 18.5. Data for years after 2023-24 have not been published, so the two-year minimum (section 11, rule 3) is not met.
